<?php

declare(strict_types=1);

namespace Meteo\Weather\Ecowitt;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Meteo\Support\Config;
use Psr\Log\LoggerInterface;

/**
 * HTTP client for the Ecowitt Cloud API v3 (see docs/ecowitt-api.md).
 *
 * - Connection and request timeouts.
 * - Retries with exponential backoff and full jitter on network errors,
 *   HTTP 429/5xx and API codes -1 (busy) / 45001 (over the limit).
 * - Client-side pacing: at most one call per second (API Key limit).
 * - Envelope validation; credentials never appear in exceptions or logs.
 */
final class EcowittClient
{
    public const array CYCLE_SECONDS = ['5min' => 300, '30min' => 1800, '4hour' => 14400, '1day' => 86400];

    /** Data groups requested from the history endpoint (call_back=all is rejected there). */
    public const array HISTORY_CALLBACKS = [
        'outdoor', 'indoor', 'pressure', 'wind', 'rainfall', 'rainfall_piezo', 'solar_and_uvi', 'lightning',
        'indoor_co2', 'co2_aqi_combo', 'pm1_aqi_combo', 'pm25_aqi_combo', 'pm10_aqi_combo',
        'pm25_ch1', 'pm25_ch2', 'pm25_ch3', 'pm25_ch4',
        'temp_and_humidity_ch1', 'temp_and_humidity_ch2', 'temp_and_humidity_ch3', 'temp_and_humidity_ch4',
        'temp_and_humidity_ch5', 'temp_and_humidity_ch6', 'temp_and_humidity_ch7', 'temp_and_humidity_ch8',
        'soil_ch1', 'soil_ch2', 'soil_ch3', 'soil_ch4', 'soil_ch5', 'soil_ch6', 'soil_ch7', 'soil_ch8',
        'temp_ch1', 'temp_ch2', 'temp_ch3', 'temp_ch4', 'temp_ch5', 'temp_ch6', 'temp_ch7', 'temp_ch8',
    ];

    /** Preferred units (ids per docs/ecowitt-api.md); values are converted from their unit strings anyway. */
    private const array UNIT_PARAMS = [
        'temp_unitid' => 1,          // °C
        'pressure_unitid' => 3,      // hPa
        'wind_speed_unitid' => 7,    // km/h
        'rainfall_unitid' => 12,     // mm
    ];

    private const float MIN_INTERVAL_SECONDS = 1.1;

    private ClientInterface $http;
    private int $requestCount = 0;
    private float $lastRequestAt = 0.0;

    /** @var \Closure(float): void */
    private \Closure $sleeper;

    /**
     * @param null|\Closure(float): void $sleeper Injectable for tests (seconds).
     */
    public function __construct(
        private readonly Config $config,
        private readonly LoggerInterface $logger,
        ?ClientInterface $http = null,
        ?\Closure $sleeper = null,
    ) {
        $this->http = $http ?? new Client([
            'base_uri' => $config->string('ecowitt.base_url') . '/',
            RequestOptions::CONNECT_TIMEOUT => $config->int('ecowitt.connect_timeout'),
            RequestOptions::TIMEOUT => $config->int('ecowitt.timeout'),
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::HEADERS => [
                'Accept' => 'application/json',
                'User-Agent' => 'EstacioMeteo/1.0 (+self-hosted weather dashboard)',
            ],
        ]);
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    public function requestCount(): int
    {
        return $this->requestCount;
    }

    /**
     * Latest observation of every sensor group.
     *
     * @return array{data: array<string, mixed>, time: ?int}
     */
    public function realTime(): array
    {
        $envelope = $this->request('device/real_time', $this->deviceParams() + self::UNIT_PARAMS + ['call_back' => 'all']);

        return ['data' => $this->dataObject($envelope), 'time' => self::intOrNull($envelope['time'] ?? null)];
    }

    /**
     * Historical observations for a window of at most 24 hours.
     *
     * @param list<string>|null $callbacks
     * @return array<string, mixed> data groups ([] when there is no data)
     */
    public function history(
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        string $cycleType = '5min',
        ?array $callbacks = null,
    ): array {
        if (!isset(self::CYCLE_SECONDS[$cycleType]) && $cycleType !== 'auto') {
            throw new \InvalidArgumentException('Invalid cycle type ' . $cycleType);
        }
        if ($end <= $start) {
            throw new \InvalidArgumentException('History end must be after start.');
        }
        if ($end->getTimestamp() - $start->getTimestamp() > 86400) {
            throw new \InvalidArgumentException('Ecowitt history requests are limited to 24 hours.');
        }

        $tz = $this->config->timezone();
        $envelope = $this->request('device/history', $this->deviceParams() + self::UNIT_PARAMS + [
            'start_date' => $start->setTimezone($tz)->format('Y-m-d H:i:s'),
            'end_date' => $end->setTimezone($tz)->format('Y-m-d H:i:s'),
            'cycle_type' => $cycleType,
            'call_back' => implode(',', $callbacks ?? self::HISTORY_CALLBACKS),
        ]);

        return $this->dataObject($envelope);
    }

    /**
     * Devices registered to the account (used for discovery and testing).
     *
     * @return list<array<string, mixed>>
     */
    public function deviceList(): array
    {
        $envelope = $this->request('device/list', [
            'application_key' => $this->config->string('ecowitt.application_key'),
            'api_key' => $this->config->string('ecowitt.api_key'),
        ]);
        $data = $envelope['data'] ?? [];
        $list = is_array($data) ? ($data['list'] ?? []) : [];

        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    /**
     * @param array<string, scalar> $params
     * @return array<string, mixed> validated envelope
     */
    private function request(string $path, array $params): array
    {
        $maxAttempts = $this->config->int('ecowitt.max_retries');
        $attempt = 0;

        while (true) {
            $attempt++;
            try {
                return $this->send($path, $params);
            } catch (EcowittException $e) {
                if (!$e->retryable || $attempt >= $maxAttempts) {
                    $this->logger->warning('Ecowitt request failed', [
                        'path' => $path,
                        'attempt' => $attempt,
                        'api_code' => $e->apiCode,
                        'http_status' => $e->httpStatus,
                        'error' => $e->getMessage(),
                    ]);
                    throw $e;
                }
                $delay = $this->backoff($attempt);
                $this->logger->notice('Ecowitt request retry', [
                    'path' => $path,
                    'attempt' => $attempt,
                    'delay_s' => round($delay, 2),
                    'error' => $e->getMessage(),
                ]);
                ($this->sleeper)($delay);
            }
        }
    }

    /**
     * @param array<string, scalar> $params
     * @return array<string, mixed>
     */
    private function send(string $path, array $params): array
    {
        $this->pace();
        $this->requestCount++;

        try {
            $response = $this->http->request('GET', $path, [RequestOptions::QUERY => $params]);
        } catch (ConnectException $e) {
            throw new EcowittException('Network error contacting Ecowitt: ' . self::stripUrl($e->getMessage()), null, null, true);
        } catch (GuzzleException $e) {
            throw new EcowittException('HTTP error contacting Ecowitt: ' . self::stripUrl($e->getMessage()), null, null, true);
        }

        $status = $response->getStatusCode();
        if ($status === 429 || $status >= 500) {
            $retryAfter = $response->getHeaderLine('Retry-After');
            if (is_numeric($retryAfter) && (float) $retryAfter > 0 && (float) $retryAfter <= 60) {
                ($this->sleeper)((float) $retryAfter);
            }
            throw new EcowittException("Ecowitt HTTP {$status}", null, $status, true);
        }
        if ($status !== 200) {
            throw new EcowittException("Ecowitt HTTP {$status}", null, $status, false);
        }

        $body = (string) $response->getBody();
        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new EcowittException('Ecowitt returned invalid JSON', null, $status, true);
        }

        return self::validateEnvelope($decoded);
    }

    /**
     * @return array<string, mixed>
     */
    public static function validateEnvelope(mixed $decoded): array
    {
        if (!is_array($decoded) || !array_key_exists('code', $decoded) || !is_numeric($decoded['code'])) {
            throw new EcowittException('Unexpected Ecowitt response structure', null, 200, false);
        }
        $code = (int) $decoded['code'];
        if ($code !== 0) {
            throw EcowittException::fromApiCode($code, is_string($decoded['msg'] ?? null) ? $decoded['msg'] : '');
        }
        if (array_key_exists('data', $decoded) && !is_array($decoded['data'])) {
            throw new EcowittException('Ecowitt "data" must be an object or an array', 0, 200, false);
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $envelope
     * @return array<string, mixed>
     */
    private function dataObject(array $envelope): array
    {
        $data = $envelope['data'] ?? [];

        // An empty result is sent as a JSON array: "data": []
        return is_array($data) && !array_is_list($data) ? $data : [];
    }

    /** @return array<string, string> */
    private function deviceParams(): array
    {
        $missing = $this->config->missingEcowittSettings();
        if ($missing !== []) {
            throw new EcowittException('Missing Ecowitt configuration: ' . implode(', ', $missing));
        }

        $params = [
            'application_key' => $this->config->string('ecowitt.application_key'),
            'api_key' => $this->config->string('ecowitt.api_key'),
        ];
        if ($this->config->string('ecowitt.mac') !== '') {
            $params['mac'] = $this->config->string('ecowitt.mac');
        } else {
            $params['imei'] = $this->config->string('ecowitt.device_id');
        }

        return $params;
    }

    private function pace(): void
    {
        $elapsed = microtime(true) - $this->lastRequestAt;
        if ($this->lastRequestAt > 0 && $elapsed < self::MIN_INTERVAL_SECONDS) {
            ($this->sleeper)(self::MIN_INTERVAL_SECONDS - $elapsed);
        }
        $this->lastRequestAt = microtime(true);
    }

    /** Exponential backoff with full jitter: random(0, min(30, 2^(n-1))) + 0.5 s. */
    private function backoff(int $attempt): float
    {
        $cap = min(30.0, 2 ** ($attempt - 1));

        return 0.5 + (random_int(0, 1000) / 1000.0) * $cap;
    }

    /** Guzzle messages include the full URL (with credentials); strip it. */
    private static function stripUrl(string $message): string
    {
        return (string) preg_replace('#https?://\S+#i', '[url]', $message);
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
