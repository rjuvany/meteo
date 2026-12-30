<?php

declare(strict_types=1);

namespace Meteo\Weather\Ecowitt;

use Meteo\Models\Measurement;
use Meteo\Models\Observation;
use Meteo\Models\SensorReading;
use Meteo\Weather\UnitConverter;

/**
 * Validates and normalises Ecowitt v3 "data" objects into Observations.
 *
 * Real-time: data.<group>.<field> = {time, unit, value}
 * History:   data.<group>.<field> = {unit, list: {"<unix>": "<value>"}}
 *
 * Values are strings; "-" (or any non-numeric text) means "no value" and
 * becomes NULL, never 0. Units are converted from each value's unit string.
 */
final class EcowittParser
{
    /**
     * Core column mapping: column => [kind, candidates in priority order].
     * Candidates are "group.field".
     */
    private const array CORE = [
        'outdoor_temperature' => ['temperature', ['outdoor.temperature']],
        'outdoor_humidity' => ['percent', ['outdoor.humidity']],
        'feels_like' => ['temperature', ['outdoor.feels_like']],
        'dew_point' => ['temperature', ['outdoor.dew_point']],
        'indoor_temperature' => ['temperature', ['indoor.temperature']],
        'indoor_humidity' => ['percent', ['indoor.humidity']],
        'pressure_relative' => ['pressure', ['pressure.relative']],
        'pressure_absolute' => ['pressure', ['pressure.absolute']],
        'wind_speed' => ['speed', ['wind.wind_speed']],
        'wind_gust' => ['speed', ['wind.wind_gust']],
        'wind_direction' => ['degrees', ['wind.wind_direction']],
        'rainfall_rate' => ['rain_rate', ['rainfall.rain_rate', 'rainfall_piezo.rain_rate']],
        'rainfall_event' => ['rain', ['rainfall.event', 'rainfall_piezo.event']],
        'rainfall_hourly' => ['rain', ['rainfall.hourly', 'rainfall_piezo.hourly']],
        'rainfall_daily' => ['rain', ['rainfall.daily', 'rainfall_piezo.daily']],
        'rainfall_weekly' => ['rain', ['rainfall.weekly', 'rainfall_piezo.weekly']],
        'rainfall_monthly' => ['rain', ['rainfall.monthly', 'rainfall_piezo.monthly']],
        'rainfall_yearly' => ['rain', ['rainfall.yearly', 'rainfall_piezo.yearly']],
        'solar_radiation' => ['solar', ['solar_and_uvi.solar']],
        'uv_index' => ['index', ['solar_and_uvi.uvi']],
        'pm1' => ['pm', ['pm1_aqi_combo.pm1']],
        'pm25' => ['pm', ['pm25_ch1.pm25', 'pm25_aqi_combo.pm25']],
        'pm10' => ['pm', ['pm10_aqi_combo.pm10']],
        'co2' => ['ppm', ['co2_aqi_combo.co2', 'indoor_co2.co2']],
        'lightning_distance' => ['distance', ['lightning.distance']],
        'lightning_count' => ['count', ['lightning.count']],
    ];

    /** Groups that never produce sensor readings. */
    private const array IGNORED_GROUPS = ['camera'];

    /**
     * @param array<string, mixed> $data
     * @param bool $keepRaw Store the original payload in the measurement.
     */
    public function parseRealTime(array $data, ?int $envelopeTime = null, bool $keepRaw = true): Observation
    {
        $measuredAt = $this->realTimeTimestamp($data, $envelopeTime);
        $measurement = new Measurement($measuredAt, 'realtime', null, $keepRaw ? $data : null);
        $observation = new Observation($measurement);

        $consumed = $this->fillCore($measurement, $observation, static function (string $group, string $field) use ($data): ?array {
            $node = $data[$group][$field] ?? null;

            return is_array($node) ? ['value' => $node['value'] ?? null, 'unit' => (string) ($node['unit'] ?? '')] : null;
        });

        foreach ($data as $group => $fields) {
            if (!is_string($group) || !is_array($fields) || in_array($group, self::IGNORED_GROUPS, true)) {
                continue;
            }
            foreach ($fields as $field => $node) {
                if (!is_string($field) || !is_array($node) || isset($consumed["{$group}.{$field}"])) {
                    continue;
                }
                $value = self::number($node['value'] ?? null);
                if ($value === null) {
                    continue;
                }
                $reading = $this->sensorReading($group, $field, $value, (string) ($node['unit'] ?? ''), $measuredAt);
                if ($reading !== null) {
                    $observation->sensorReadings[] = $reading;
                }
            }
        }

        return $observation;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<int, Observation> keyed by Unix timestamp, sorted ascending
     */
    public function parseHistory(array $data, string $cycleType): array
    {
        $resolution = EcowittClient::CYCLE_SECONDS[$cycleType] ?? null;

        // Index: timestamp => "group.field" => [value, unit]
        $index = [];
        foreach ($data as $group => $fields) {
            if (!is_string($group) || !is_array($fields) || in_array($group, self::IGNORED_GROUPS, true)) {
                continue;
            }
            foreach ($fields as $field => $node) {
                if (!is_string($field) || !is_array($node) || !is_array($node['list'] ?? null)) {
                    continue;
                }
                $unit = (string) ($node['unit'] ?? '');
                foreach ($node['list'] as $ts => $value) {
                    if (!is_numeric($ts) || (int) $ts <= 0) {
                        continue;
                    }
                    $index[(int) $ts]["{$group}.{$field}"] = ['value' => $value, 'unit' => $unit];
                }
            }
        }
        ksort($index);

        $observations = [];
        foreach ($index as $ts => $values) {
            $measuredAt = new \DateTimeImmutable('@' . $ts);
            $measurement = new Measurement($measuredAt, 'history', $resolution, null);
            $observation = new Observation($measurement);

            $consumed = $this->fillCore($measurement, $observation, static function (string $group, string $field) use ($values): ?array {
                return $values["{$group}.{$field}"] ?? null;
            });

            foreach ($values as $key => $node) {
                if (isset($consumed[$key])) {
                    continue;
                }
                [$group, $field] = explode('.', $key, 2);
                $value = self::number($node['value']);
                if ($value === null) {
                    continue;
                }
                $reading = $this->sensorReading($group, $field, $value, $node['unit'], $measuredAt);
                if ($reading !== null) {
                    $observation->sensorReadings[] = $reading;
                }
            }

            if ($measurement->hasData() || $observation->sensorReadings !== []) {
                $observations[$ts] = $observation;
            }
        }

        return $observations;
    }

    /**
     * Groups and fields present in a real-time payload, for sensor discovery.
     *
     * @param array<string, mixed> $data
     * @return array<string, array<string, string>> group => field => unit
     */
    public function describe(array $data): array
    {
        $out = [];
        foreach ($data as $group => $fields) {
            if (!is_string($group) || !is_array($fields)) {
                continue;
            }
            foreach ($fields as $field => $node) {
                if (is_string($field) && is_array($node)) {
                    $out[$group][$field] = (string) ($node['unit'] ?? '');
                }
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * @param callable(string, string): ?array{value: mixed, unit: string} $lookup
     * @return array<string, true> consumed "group.field" keys
     */
    private function fillCore(Measurement $m, Observation $observation, callable $lookup): array
    {
        $consumed = [];

        foreach (self::CORE as $column => [$kind, $candidates]) {
            foreach ($candidates as $candidate) {
                [$group, $field] = explode('.', $candidate, 2);
                $node = $lookup($group, $field);
                if ($node === null) {
                    continue;
                }
                $consumed[$candidate] = true;
                $raw = self::number($node['value']);
                if ($raw === null) {
                    continue;
                }
                [$value, $estimated] = $this->convert($kind, $raw, $node['unit']);
                if ($value === null) {
                    $observation->warnings[] = sprintf('Unsupported unit "%s" for %s', $node['unit'], $candidate);
                    continue;
                }
                if (!$m->has($column)) {
                    $m->set($column, $value, $estimated);
                }
                break;
            }
        }

        // The consumed set also covers lower-priority candidates so they are
        // not duplicated as sensor readings.
        foreach (self::CORE as [, $candidates]) {
            foreach ($candidates as $candidate) {
                [$group, $field] = explode('.', $candidate, 2);
                if ($lookup($group, $field) !== null) {
                    $consumed[$candidate] = true;
                }
            }
        }

        return $consumed;
    }

    /** @return array{0: float|int|null, 1: bool} [normalised value, estimated?] */
    private function convert(string $kind, float $value, string $unit): array
    {
        return match ($kind) {
            'temperature' => [self::round(UnitConverter::temperature($value, $unit), 2), false],
            'pressure' => [self::round(UnitConverter::pressure($value, $unit), 2), false],
            'speed' => [self::round(UnitConverter::speed($value, $unit), 2), false],
            'rain' => [self::round(UnitConverter::rainfall($value, $unit), 2), false],
            'rain_rate' => [self::round(UnitConverter::rainRate($value, $unit), 2), false],
            'solar' => (static function () use ($value, $unit): array {
                [$v, $estimated] = UnitConverter::solar($value, $unit);

                return [self::round($v, 1), $estimated];
            })(),
            'distance' => [self::round(UnitConverter::distance($value, $unit), 1), false],
            'percent' => [UnitConverter::passthrough($value, $unit, '%'), false],
            'degrees' => [UnitConverter::passthrough($value, $unit, '°'), false],
            'pm' => [UnitConverter::passthrough($value, $unit, 'µg/m³'), false],
            'ppm' => [UnitConverter::passthrough($value, $unit, 'ppm'), false],
            'index', 'count' => [$value, false],
            default => [null, false],
        };
    }

    private function sensorReading(string $group, string $field, float $value, string $unit, \DateTimeImmutable $at): ?SensorReading
    {
        $channel = preg_match('/(?:ch|_)(\d+)$/', $group === 'battery' ? $field : $group, $m) ? (int) $m[1] : null;

        if ($group === 'battery') {
            return new SensorReading('battery.' . $field, 'battery', $channel, 'battery', $value, $unit, $at);
        }

        $normalizedUnit = UnitConverter::normalizeUnit($unit);
        if (in_array($normalizedUnit, ['°c', '°f', 'c', 'f'], true) || str_contains($field, 'temp')) {
            $converted = UnitConverter::temperature($value, $unit);
            if ($converted !== null) {
                $value = round($converted, 2);
                $unit = '°C';
            }
        }

        $type = match (true) {
            str_starts_with($group, 'temp_and_humidity_ch') => 'temperature_humidity',
            str_starts_with($group, 'temp_ch') => 'temperature',
            str_starts_with($group, 'soil_ch') => 'soil',
            str_starts_with($group, 'ch_soil_ec') => 'soil_ec',
            str_starts_with($group, 'leaf_ch') => 'leaf_wetness',
            str_starts_with($group, 'pm25_ch') => 'pm25',
            str_starts_with($group, 'ch_lds') => 'laser_distance',
            str_starts_with($group, 'water_leak') => 'leak',
            str_contains($group, 'aqi_combo') || $group === 'indoor_co2' => 'air_quality',
            in_array($group, ['outdoor', 'indoor', 'pressure', 'wind', 'rainfall', 'rainfall_piezo', 'solar_and_uvi', 'lightning'], true) => 'station',
            default => 'other',
        };

        $metric = match ($field) {
            'soilmoisture' => 'soil_moisture',
            default => $field,
        };

        return new SensorReading($group, $type, $channel, $metric, $value, $unit, $at);
    }

    /** @param array<string, mixed> $data */
    private function realTimeTimestamp(array $data, ?int $envelopeTime): \DateTimeImmutable
    {
        $candidates = [
            $data['outdoor']['temperature']['time'] ?? null,
            $data['pressure']['absolute']['time'] ?? null,
            $data['indoor']['temperature']['time'] ?? null,
        ];
        foreach ($candidates as $candidate) {
            if (is_numeric($candidate) && (int) $candidate > 0) {
                return new \DateTimeImmutable('@' . (int) $candidate);
            }
        }
        if ($envelopeTime !== null && $envelopeTime > 0) {
            return new \DateTimeImmutable('@' . $envelopeTime);
        }

        throw new EcowittException('Real-time payload has no usable timestamp');
    }

    private static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (float) $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return is_numeric($value) ? (float) $value : null;
    }

    private static function round(?float $value, int $precision): ?float
    {
        return $value === null ? null : round($value, $precision);
    }
}
