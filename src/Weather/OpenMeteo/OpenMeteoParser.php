<?php

declare(strict_types=1);

namespace Meteo\Weather\OpenMeteo;

/**
 * Validates an Open-Meteo response and maps it to forecast rows.
 * Missing values are NULL; unexpected units or structure reject the response.
 */
final class OpenMeteoParser
{
    /** @var array<string, array{0: string, 1: string, 2: bool}> API variable => [column, expected unit, integer] */
    public const array VARIABLES = [
        'weather_code' => ['weather_code', 'wmo code', true],
        'temperature_2m_min' => ['temperature_min', '°C', false],
        'temperature_2m_max' => ['temperature_max', '°C', false],
        'precipitation_sum' => ['precipitation_sum', 'mm', false],
        'precipitation_probability_max' => ['precipitation_probability', '%', true],
        'wind_speed_10m_max' => ['wind_speed_max', 'km/h', false],
        'wind_gusts_10m_max' => ['wind_gust_max', 'km/h', false],
        'wind_direction_10m_dominant' => ['wind_direction', '°', true],
    ];

    /**
     * @param array<string, mixed> $response
     * @return non-empty-list<array<string, string|int|float|null>> one row per local day
     */
    public static function parse(array $response): array
    {
        $daily = $response['daily'] ?? null;
        $units = $response['daily_units'] ?? null;
        $dates = is_array($daily) ? ($daily['time'] ?? null) : null;
        if (!is_array($units) || !is_array($dates) || !array_is_list($dates) || $dates === []) {
            throw new OpenMeteoException('Unexpected Open-Meteo response structure');
        }

        foreach (self::VARIABLES as $variable => [, $unit]) {
            $values = $daily[$variable] ?? null;
            if (!is_array($values) || count($values) !== count($dates)) {
                throw new OpenMeteoException("Open-Meteo response lacks a complete \"{$variable}\" series");
            }
            if (($units[$variable] ?? null) !== $unit) {
                throw new OpenMeteoException("Unexpected Open-Meteo unit for \"{$variable}\"");
            }
        }

        $rows = [];
        foreach ($dates as $i => $date) {
            $parsed = is_string($date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
            if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
                throw new OpenMeteoException('Invalid date in Open-Meteo response');
            }
            $row = ['forecast_date' => $date];
            foreach (self::VARIABLES as $variable => [$column, , $integer]) {
                $value = $daily[$variable][$i] ?? null;
                $row[$column] = match (true) {
                    !is_int($value) && !is_float($value) => null,
                    $integer => (int) round($value),
                    default => (float) $value,
                };
            }
            $rows[] = $row;
        }

        return $rows;
    }
}
