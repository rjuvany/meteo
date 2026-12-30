<?php

declare(strict_types=1);

namespace Meteo\Services;

use Meteo\Repositories\HistoryRepository;
use Meteo\Repositories\MeasurementRepository;
use Meteo\Repositories\SummaryRepository;
use Meteo\Repositories\SyncLogRepository;
use Meteo\Support\Config;
use Meteo\Weather\Astronomy;
use Meteo\Weather\Calculations;
use Meteo\Weather\Metrics;
use Meteo\Weather\WeatherCondition;

/**
 * Builds the live dashboard payload (used for server-side rendering and
 * GET /api/v1/weather/current). Timestamps are ISO 8601 with offset.
 */
final class CurrentWeatherService
{
    public function __construct(
        private readonly Config $config,
        private readonly MeasurementRepository $measurements,
        private readonly SummaryRepository $summaries,
        private readonly HistoryRepository $history,
        private readonly SyncLogRepository $logs,
        private readonly Astronomy $astronomy,
    ) {
    }

    /**
     * @param array<string, mixed>|null $station
     * @return array<string, mixed>
     */
    public function current(?array $station, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now');
        $tz = $this->config->timezone();
        $payload = [
            'station' => $this->stationInfo($station),
            'generated_at' => self::iso($now, $tz),
            'demo' => $this->config->isDemo(),
            'measured_at' => null,
            'age_seconds' => null,
            'status' => 'no_data',
            'stale' => true,
            'stale_threshold' => $this->config->int('weather.stale_threshold'),
            'refresh_interval' => $this->config->int('weather.refresh_interval'),
            'values' => [],
            'derived' => [],
            'flags' => [],
            'astronomy' => $this->astronomy($now),
        ];
        if ($station === null) {
            return $payload;
        }

        $stationId = (int) $station['id'];
        $latest = $this->measurements->latest($stationId);
        $lastSync = $this->logs->last($stationId);
        $lastSuccess = $this->logs->lastSuccessful($stationId);
        $payload['last_sync'] = [
            'at' => isset($lastSync['started_at']) ? self::iso(new \DateTimeImmutable((string) $lastSync['started_at']), $tz) : null,
            'status' => $lastSync['status'] ?? null,
            'last_success_at' => isset($lastSuccess['finished_at']) ? self::iso(new \DateTimeImmutable((string) $lastSuccess['finished_at']), $tz) : null,
        ];

        if ($latest === null) {
            return $payload;
        }

        $measuredAt = new \DateTimeImmutable((string) $latest['measured_at']);
        $age = $now->getTimestamp() - $measuredAt->getTimestamp();
        $stale = $age > $this->config->int('weather.stale_threshold');
        $syncFailing = ($lastSync['status'] ?? null) === 'failed';

        $values = [];
        foreach (Metrics::MEASUREMENT_COLUMNS as $column) {
            $values[$column] = $latest[$column] === null ? null : (float) $latest[$column];
        }
        $flags = (array) json_decode((string) $latest['quality_flags'], true);
        foreach (array_keys($flags) as $column) {
            if (($flags[$column] ?? '') !== 'spans_gap' && array_key_exists($column, $values)) {
                // Suspicious values are reported in "flags" and not shown as current values.
                $values[$column] = null;
            }
        }

        $payload['measured_at'] = self::iso($measuredAt, $tz);
        $payload['age_seconds'] = $age;
        $payload['stale'] = $stale;
        $payload['status'] = match (true) {
            $age > 3 * $this->config->int('weather.stale_threshold') => 'offline',
            $stale || $syncFailing => 'stale',
            default => 'online',
        };
        $payload['values'] = $values;
        $payload['derived'] = self::pgArray((string) $latest['derived_fields']);
        $payload['flags'] = $flags;
        $payload['source'] = $latest['data_source'];

        // Today's statistics (local day).
        $today = $now->setTimezone($tz)->format('Y-m-d');
        $summary = $this->summaries->day($stationId, $today);
        $payload['today'] = $summary === null ? null : [
            'date' => $today,
            'temperature_min' => self::f($summary['temperature_min']),
            'temperature_min_at' => self::isoOrNull($summary['temperature_min_at'], $tz),
            'temperature_max' => self::f($summary['temperature_max']),
            'temperature_max_at' => self::isoOrNull($summary['temperature_max_at'], $tz),
            'humidity_min' => self::f($summary['humidity_min']),
            'humidity_max' => self::f($summary['humidity_max']),
            'pressure_min' => self::f($summary['pressure_min']),
            'pressure_max' => self::f($summary['pressure_max']),
            'wind_gust_max' => self::f($summary['wind_gust_max']),
            'wind_gust_max_at' => self::isoOrNull($summary['wind_gust_max_at'], $tz),
            'rainfall_total' => self::f($summary['rainfall_total']),
            'rainfall_rate_max' => self::f($summary['rainfall_rate_max']),
            'solar_radiation_max' => self::f($summary['solar_radiation_max']),
            'uv_index_max' => self::f($summary['uv_index_max']),
            'measurement_count' => (int) $summary['measurement_count'],
        ];

        // Trends.
        $hourAgo = $this->measurements->nearestBefore($stationId, $measuredAt->modify('-1 hour'), 1200);
        $threeHoursAgo = $this->measurements->nearestBefore($stationId, $measuredAt->modify('-3 hours'), 1800);
        $tDelta = self::delta($values['outdoor_temperature'], $hourAgo['outdoor_temperature'] ?? null);
        $hDelta = self::delta($values['outdoor_humidity'], $hourAgo['outdoor_humidity'] ?? null);
        $pDelta = self::delta($values['pressure_relative'], $threeHoursAgo['pressure_relative'] ?? null);
        $payload['trends'] = [
            'temperature' => ['delta_1h' => $tDelta, 'trend' => Calculations::temperatureTrend($tDelta)],
            'humidity' => ['delta_1h' => $hDelta],
            'pressure' => ['delta_3h' => $pDelta] + (Calculations::pressureTendency($pDelta) ?? ['trend' => null, 'rate' => null]),
        ];

        // Wind.
        $payload['wind'] = [
            'beaufort' => Calculations::beaufort($values['wind_speed']),
            'compass_index' => Calculations::compassIndex($values['wind_direction']),
            'calm' => $values['wind_speed'] !== null && $values['wind_speed'] < $this->config->float('weather.calm_threshold'),
        ];

        // Rain.
        $payload['rain'] = [
            'intensity' => Calculations::rainIntensity($values['rainfall_rate']),
            'last_hour' => $values['rainfall_hourly'] ?? $this->history->rainSum($stationId, $measuredAt->modify('-1 hour'), $measuredAt),
            'today' => $values['rainfall_daily'] ?? ($payload['today']['rainfall_total'] ?? null),
            'last_24h' => $this->history->rainSum($stationId, $measuredAt->modify('-24 hours'), $measuredAt),
            'week' => $values['rainfall_weekly'] ?? $this->summaries->rainTotal($stationId, $now->setTimezone($tz)->modify('monday this week')->format('Y-m-d'), $today),
            'month' => $values['rainfall_monthly'] ?? $this->summaries->rainTotal($stationId, $now->setTimezone($tz)->format('Y-m-01'), $today),
            'year' => $values['rainfall_yearly'] ?? $this->summaries->rainTotal($stationId, $now->setTimezone($tz)->format('Y-01-01'), $today),
            'counters_from_station' => $values['rainfall_daily'] !== null,
            'last_rain_at' => self::isoOrNull($this->history->lastRainAt($stationId), $tz),
        ];

        $payload['uv'] = ['risk' => Calculations::uvRisk($values['uv_index'])];
        $payload['air'] = [
            'pm25' => Calculations::airQualityBand($values['pm25'], 'pm25'),
            'pm10' => Calculations::airQualityBand($values['pm10'], 'pm10'),
            'co2' => Calculations::co2Band($values['co2']),
        ];

        $elevation = $this->astronomy->solarElevation($measuredAt);
        $payload['condition'] = WeatherCondition::describe(
            $values['rainfall_rate'],
            $values['solar_radiation'],
            $elevation,
            $values['outdoor_temperature'],
            $values['outdoor_humidity'],
            $values['dew_point'],
            $values['wind_speed'],
        ) + ['solar_elevation' => round($elevation, 1)];

        return $payload;
    }

    /** @return array<string, mixed> */
    public function astronomy(\DateTimeImmutable $now): array
    {
        $tz = $this->config->timezone();
        $sun = $this->astronomy->sun($now);
        $moon = Astronomy::moon($now);

        return [
            'sunrise' => $sun['sunrise'] ? self::iso($sun['sunrise'], $tz) : null,
            'sunset' => $sun['sunset'] ? self::iso($sun['sunset'], $tz) : null,
            'solar_noon' => $sun['solar_noon'] ? self::iso($sun['solar_noon'], $tz) : null,
            'day_length_seconds' => $sun['day_length_seconds'],
            'polar' => $sun['polar'],
            'is_day' => $this->astronomy->solarElevation($now) > -0.833,
            'moon' => $moon,
        ];
    }

    /**
     * @param array<string, mixed>|null $station
     * @return array<string, mixed>
     */
    private function stationInfo(?array $station): array
    {
        return [
            'name' => $this->config->string('station.name'),
            'location' => $this->config->string('station.location'),
            'latitude' => $this->config->float('station.latitude'),
            'longitude' => $this->config->float('station.longitude'),
            'altitude' => $this->config->float('station.altitude'),
            'timezone' => $this->config->string('app.timezone'),
            'model' => $station['model'] ?? null,
        ];
    }

    public static function iso(\DateTimeImmutable $at, \DateTimeZone $tz): string
    {
        return $at->setTimezone($tz)->format(DATE_ATOM);
    }

    private static function isoOrNull(mixed $value, \DateTimeZone $tz): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::iso(new \DateTimeImmutable((string) $value), $tz);
    }

    private static function f(mixed $value): ?float
    {
        return $value === null ? null : round((float) $value, 2);
    }

    private static function delta(?float $now, mixed $before): ?float
    {
        if ($now === null || $before === null) {
            return null;
        }

        return round($now - (float) $before, 2);
    }

    /** @return list<string> */
    private static function pgArray(string $literal): array
    {
        $inner = trim($literal, '{}');
        if ($inner === '') {
            return [];
        }

        return array_map(static fn (string $v): string => trim($v, '"'), explode(',', $inner));
    }
}
