<?php

declare(strict_types=1);

namespace Meteo\Services;

use Meteo\Repositories\ForecastRepository;
use Meteo\Repositories\StationRepository;
use Meteo\Repositories\SyncLogRepository;
use Meteo\Support\Config;
use Meteo\Weather\Calculations;
use Meteo\Weather\OpenMeteo\OpenMeteoClient;
use Meteo\Weather\OpenMeteo\OpenMeteoParser;
use Meteo\Weather\OpenMeteo\WmoCode;

/**
 * Third-party daily forecast from Open-Meteo, stored and shown unmodified
 * and always apart from the station's measurements.
 */
final class ForecastService
{
    public const int DAYS = 3;
    /** Shown with a warning beyond this age. */
    public const int STALE_SECONDS = 6 * 3600;
    /** Not shown at all beyond this age. */
    public const int EXPIRED_SECONDS = 24 * 3600;

    public const array SOURCE = [
        'name' => 'Open-Meteo.com',
        'url' => 'https://open-meteo.com/',
        'license' => 'CC BY 4.0',
        'license_url' => 'https://creativecommons.org/licenses/by/4.0/',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly OpenMeteoClient $client,
        private readonly ForecastRepository $forecasts,
        private readonly StationRepository $stations,
        private readonly SyncLogRepository $logs,
    ) {
    }

    /** Fetches and stores the forecast. A failure keeps the previous one. Returns the days stored. */
    public function refresh(): int
    {
        if (!$this->config->forecastEnabled()) {
            throw new \LogicException('The forecast is disabled.');
        }
        $stationId = (int) $this->stations->ensure($this->config, false)['id'];
        $logId = $this->logs->start($stationId, 'weather:forecast');

        try {
            $rows = OpenMeteoParser::parse($this->client->daily());
            $this->forecasts->replace($stationId, $rows, new \DateTimeImmutable('now'));
        } catch (\Throwable $e) {
            $this->logs->finish($logId, 'failed', [
                'http_requests' => $this->client->requestCount(),
                'error_message' => $e->getMessage(),
            ]);
            throw $e;
        }

        $this->logs->finish($logId, 'success', [
            'http_requests' => $this->client->requestCount(),
            'records_fetched' => count($rows),
            'records_inserted' => count($rows),
        ]);

        return count($rows);
    }

    /** @return array<string, mixed> */
    public function forecast(?int $stationId, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now');
        $tz = $this->config->timezone();
        $rows = $stationId === null || !$this->config->forecastEnabled()
            ? []
            : $this->forecasts->from($stationId, $now->setTimezone($tz)->format('Y-m-d'), self::DAYS);

        return self::present($rows, $now, $tz);
    }

    /**
     * @param list<array<string, mixed>> $rows Stored rows in date order.
     * @return array<string, mixed>
     */
    public static function present(array $rows, \DateTimeImmutable $now, \DateTimeZone $tz): array
    {
        $today = $now->setTimezone($tz)->format('Y-m-d');
        $rows = array_slice(array_values(array_filter($rows, static fn (array $r): bool => $r['forecast_date'] >= $today)), 0, self::DAYS);
        $fetchedAt = $rows === [] ? null : new \DateTimeImmutable((string) $rows[0]['fetched_at']);
        $age = $fetchedAt === null ? null : $now->getTimestamp() - $fetchedAt->getTimestamp();
        if ($age === null || $age > self::EXPIRED_SECONDS) {
            $rows = [];
        }

        return [
            'available' => $rows !== [],
            'fetched_at' => $fetchedAt?->setTimezone($tz)->format(DATE_ATOM),
            'stale' => $age === null || $age > self::STALE_SECONDS,
            'stale_threshold' => self::STALE_SECONDS,
            'expiry_threshold' => self::EXPIRED_SECONDS,
            'source' => self::SOURCE,
            'days' => array_map(self::day(...), $rows),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function day(array $row): array
    {
        $float = static fn (string $key): ?float => $row[$key] === null ? null : round((float) $row[$key], 1);
        $int = static fn (string $key): ?int => $row[$key] === null ? null : (int) $row[$key];
        $code = $int('weather_code');

        return [
            'date' => $row['forecast_date'],
            'weather_code' => $code,
            'condition' => WmoCode::condition($code),
            'icon' => WmoCode::icon($code),
            'temperature_min' => $float('temperature_min'),
            'temperature_max' => $float('temperature_max'),
            'precipitation_sum' => $float('precipitation_sum'),
            'precipitation_probability' => $int('precipitation_probability'),
            'wind_speed_max' => $float('wind_speed_max'),
            'wind_gust_max' => $float('wind_gust_max'),
            'wind_direction' => $int('wind_direction'),
            'compass_index' => Calculations::compassIndex($float('wind_direction')),
        ];
    }
}
