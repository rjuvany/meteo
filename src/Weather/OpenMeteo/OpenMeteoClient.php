<?php

declare(strict_types=1);

namespace Meteo\Weather\OpenMeteo;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Meteo\Support\Config;
use Psr\Log\LoggerInterface;

/**
 * HTTP client for the Open-Meteo forecast API (https://open-meteo.com/en/docs).
 * No API key; free for non-commercial use, data under CC BY 4.0.
 */
final class OpenMeteoClient
{
    /** One spare day, so three remain between local midnight and the next run. */
    public const int FORECAST_DAYS = 4;

    private const int MAX_ATTEMPTS = 3;
    private const float MAX_RETRY_AFTER = 60.0;

    private ClientInterface $http;
    private int $requestCount = 0;

    /** @var \Closure(float): void */
    private \Closure $sleeper;

    /** @param null|\Closure(float): void $sleeper Injectable for tests (seconds). */
    public function __construct(
        private readonly Config $config,
        private readonly LoggerInterface $logger,
        ?ClientInterface $http = null,
        ?\Closure $sleeper = null,
    ) {
        $this->http = $http ?? new Client([
            'base_uri' => $config->string('forecast.base_url') . '/',
            RequestOptions::CONNECT_TIMEOUT => 5,
            RequestOptions::TIMEOUT => 15,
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

    /** @return array<string, mixed> decoded response */
    public function daily(): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->send();
            } catch (OpenMeteoException $e) {
                $context = ['attempt' => $attempt, 'http_status' => $e->httpStatus, 'error' => $e->getMessage()];
                if (!$e->retryable || $attempt >= self::MAX_ATTEMPTS) {
                    $this->logger->warning('Open-Meteo request failed', $context);
                    throw $e;
                }
                $this->logger->notice('Open-Meteo request retry', $context);
                // Exponential backoff with full jitter, or the server's Retry-After if longer.
                $backoff = 0.5 + random_int(0, 1000) / 1000 * 2 ** $attempt;
                ($this->sleeper)(max($backoff, $e->retryAfter));
            }
        }
    }

    /** @return array<string, mixed> */
    private function send(): array
    {
        $this->requestCount++;

        try {
            $response = $this->http->request('GET', 'forecast', [RequestOptions::QUERY => [
                // Two decimals (about 1 km) suffice for the model grid and do not reveal the exact site.
                'latitude' => round($this->config->float('station.latitude'), 2),
                'longitude' => round($this->config->float('station.longitude'), 2),
                'elevation' => $this->config->float('station.altitude'),
                'daily' => implode(',', array_keys(OpenMeteoParser::VARIABLES)),
                'timezone' => $this->config->string('app.timezone'),
                'forecast_days' => self::FORECAST_DAYS,
                'temperature_unit' => 'celsius',
                'wind_speed_unit' => 'kmh',
                'precipitation_unit' => 'mm',
            ]]);
        } catch (GuzzleException $e) {
            $message = (string) preg_replace('#https?://\S+#i', '[url]', $e->getMessage());
            throw new OpenMeteoException('Network error contacting Open-Meteo: ' . $message, null, true);
        }

        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true, 32);
        if ($status !== 200) {
            $reason = is_array($decoded) && is_string($decoded['reason'] ?? null) ? ': ' . mb_substr($decoded['reason'], 0, 200) : '';
            $retryAfter = $response->getHeaderLine('Retry-After');
            throw new OpenMeteoException(
                "Open-Meteo HTTP {$status}{$reason}",
                $status,
                $status === 429 || $status >= 500,
                is_numeric($retryAfter) ? min(self::MAX_RETRY_AFTER, max(0.0, (float) $retryAfter)) : 0.0,
            );
        }
        if (!is_array($decoded)) {
            throw new OpenMeteoException('Open-Meteo returned invalid JSON', $status, true);
        }

        return $decoded;
    }
}
