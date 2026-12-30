<?php

declare(strict_types=1);

namespace Meteo\Weather;

/**
 * Allowlisted metric catalogue. Every metric exposed by the API, stored in
 * weather_measurements or aggregated is defined here once.
 *
 * aggregation:
 *   avg       arithmetic mean
 *   max       maximum (e.g. gusts, rain rate)
 *   sum       total (rainfall increments only)
 *   circular  vector mean of directions, calm excluded
 */
final class Metrics
{
    /**
     * @var array<string, array{column: string, unit: string, aggregation: string, decimals: int, min: float, max: float, group: string}>
     */
    private const array DEFINITIONS = [
        'outdoor_temperature' => ['column' => 'outdoor_temperature', 'unit' => '°C', 'aggregation' => 'avg', 'decimals' => 1, 'min' => -40.0, 'max' => 55.0, 'group' => 'temperature'],
        'indoor_temperature' => ['column' => 'indoor_temperature', 'unit' => '°C', 'aggregation' => 'avg', 'decimals' => 1, 'min' => -10.0, 'max' => 50.0, 'group' => 'temperature'],
        'feels_like' => ['column' => 'feels_like', 'unit' => '°C', 'aggregation' => 'avg', 'decimals' => 1, 'min' => -60.0, 'max' => 70.0, 'group' => 'temperature'],
        'dew_point' => ['column' => 'dew_point', 'unit' => '°C', 'aggregation' => 'avg', 'decimals' => 1, 'min' => -60.0, 'max' => 40.0, 'group' => 'temperature'],
        'heat_index' => ['column' => 'heat_index', 'unit' => '°C', 'aggregation' => 'avg', 'decimals' => 1, 'min' => 20.0, 'max' => 80.0, 'group' => 'temperature'],
        'wind_chill' => ['column' => 'wind_chill', 'unit' => '°C', 'aggregation' => 'avg', 'decimals' => 1, 'min' => -70.0, 'max' => 15.0, 'group' => 'temperature'],
        'outdoor_humidity' => ['column' => 'outdoor_humidity', 'unit' => '%', 'aggregation' => 'avg', 'decimals' => 0, 'min' => 1.0, 'max' => 100.0, 'group' => 'humidity'],
        'indoor_humidity' => ['column' => 'indoor_humidity', 'unit' => '%', 'aggregation' => 'avg', 'decimals' => 0, 'min' => 1.0, 'max' => 100.0, 'group' => 'humidity'],
        'pressure_relative' => ['column' => 'pressure_relative', 'unit' => 'hPa', 'aggregation' => 'avg', 'decimals' => 1, 'min' => 900.0, 'max' => 1085.0, 'group' => 'pressure'],
        'pressure_absolute' => ['column' => 'pressure_absolute', 'unit' => 'hPa', 'aggregation' => 'avg', 'decimals' => 1, 'min' => 500.0, 'max' => 1085.0, 'group' => 'pressure'],
        'wind_speed' => ['column' => 'wind_speed', 'unit' => 'km/h', 'aggregation' => 'avg', 'decimals' => 1, 'min' => 0.0, 'max' => 250.0, 'group' => 'wind'],
        'wind_gust' => ['column' => 'wind_gust', 'unit' => 'km/h', 'aggregation' => 'max', 'decimals' => 1, 'min' => 0.0, 'max' => 350.0, 'group' => 'wind'],
        'wind_direction' => ['column' => 'wind_direction', 'unit' => '°', 'aggregation' => 'circular', 'decimals' => 0, 'min' => 0.0, 'max' => 360.0, 'group' => 'wind'],
        'rainfall' => ['column' => 'rainfall_increment', 'unit' => 'mm', 'aggregation' => 'sum', 'decimals' => 1, 'min' => 0.0, 'max' => 150.0, 'group' => 'rain'],
        'rainfall_rate' => ['column' => 'rainfall_rate', 'unit' => 'mm/h', 'aggregation' => 'max', 'decimals' => 1, 'min' => 0.0, 'max' => 500.0, 'group' => 'rain'],
        'solar_radiation' => ['column' => 'solar_radiation', 'unit' => 'W/m²', 'aggregation' => 'avg', 'decimals' => 0, 'min' => 0.0, 'max' => 1800.0, 'group' => 'solar'],
        'uv_index' => ['column' => 'uv_index', 'unit' => '', 'aggregation' => 'avg', 'decimals' => 1, 'min' => 0.0, 'max' => 20.0, 'group' => 'solar'],
        'pm1' => ['column' => 'pm1', 'unit' => 'µg/m³', 'aggregation' => 'avg', 'decimals' => 1, 'min' => 0.0, 'max' => 1000.0, 'group' => 'air'],
        'pm25' => ['column' => 'pm25', 'unit' => 'µg/m³', 'aggregation' => 'avg', 'decimals' => 1, 'min' => 0.0, 'max' => 1000.0, 'group' => 'air'],
        'pm10' => ['column' => 'pm10', 'unit' => 'µg/m³', 'aggregation' => 'avg', 'decimals' => 1, 'min' => 0.0, 'max' => 2000.0, 'group' => 'air'],
        'co2' => ['column' => 'co2', 'unit' => 'ppm', 'aggregation' => 'avg', 'decimals' => 0, 'min' => 250.0, 'max' => 10000.0, 'group' => 'air'],
    ];

    /**
     * Columns of weather_measurements that hold numeric observations
     * (superset of metric columns: includes station rain counters).
     */
    public const array MEASUREMENT_COLUMNS = [
        'outdoor_temperature', 'indoor_temperature', 'outdoor_humidity', 'indoor_humidity',
        'feels_like', 'dew_point', 'heat_index', 'wind_chill',
        'pressure_relative', 'pressure_absolute',
        'wind_speed', 'wind_gust', 'wind_direction',
        'rainfall_rate', 'rainfall_event', 'rainfall_hourly', 'rainfall_daily', 'rainfall_weekly',
        'rainfall_monthly', 'rainfall_yearly', 'rainfall_increment',
        'solar_radiation', 'uv_index', 'pm1', 'pm25', 'pm10', 'co2',
        'lightning_distance', 'lightning_count',
    ];

    /** Columns stored as integers. */
    public const array INTEGER_COLUMNS = ['outdoor_humidity', 'indoor_humidity', 'wind_direction', 'co2', 'lightning_count'];

    public static function exists(string $metric): bool
    {
        return isset(self::DEFINITIONS[$metric]);
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    /** @return array{column: string, unit: string, aggregation: string, decimals: int, min: float, max: float, group: string} */
    public static function get(string $metric): array
    {
        if (!isset(self::DEFINITIONS[$metric])) {
            throw new \InvalidArgumentException(sprintf('Unknown metric "%s".', $metric));
        }

        return self::DEFINITIONS[$metric];
    }

    public static function column(string $metric): string
    {
        return self::get($metric)['column'];
    }

    /** @return array<string, array{column: string, unit: string, aggregation: string, decimals: int, min: float, max: float, group: string}> */
    public static function all(): array
    {
        return self::DEFINITIONS;
    }

    /** Metric name for a measurement column, if one exists. */
    public static function forColumn(string $column): ?string
    {
        foreach (self::DEFINITIONS as $name => $definition) {
            if ($definition['column'] === $column) {
                return $name;
            }
        }

        return null;
    }
}
