<?php

declare(strict_types=1);

namespace Meteo\Weather;

/**
 * Describes current conditions using ONLY measured data. No forecast and
 * no remote observation is used.
 *
 * - Rain is measured (rain rate > 0).
 * - Day/night comes from the computed solar elevation.
 * - Sky cover is ESTIMATED from the ratio of measured solar radiation to
 *   the theoretical clear-sky radiation (Haurwitz), and only when the sun
 *   is at least 10° high; the result is marked "estimated".
 * - Mist is ESTIMATED from humidity ≥ 97 % with a dew-point spread ≤ 1 °C
 *   and light wind.
 */
final class WeatherCondition
{
    /**
     * @return array{code: string, is_day: bool, estimated: bool, windy: bool, rain_intensity: ?string, clear_sky_ratio: ?float}
     */
    public static function describe(
        ?float $rainRate,
        ?float $solarRadiation,
        float $solarElevation,
        ?float $temperature,
        ?float $humidity,
        ?float $dewPoint,
        ?float $windSpeed,
    ): array {
        $isDay = $solarElevation > -0.833;
        $windy = $windSpeed !== null && $windSpeed >= 39.0;
        $intensity = Calculations::rainIntensity($rainRate);
        $ratio = null;

        if ($intensity !== null && $intensity !== 'none') {
            return [
                'code' => 'rain',
                'is_day' => $isDay,
                'estimated' => false,
                'windy' => $windy,
                'rain_intensity' => $intensity,
                'clear_sky_ratio' => null,
            ];
        }

        $spread = ($temperature !== null && $dewPoint !== null) ? $temperature - $dewPoint : null;
        if ($humidity !== null && $humidity >= 97 && $spread !== null && $spread <= 1.0 && ($windSpeed === null || $windSpeed < 10)) {
            return [
                'code' => 'mist',
                'is_day' => $isDay,
                'estimated' => true,
                'windy' => false,
                'rain_intensity' => $intensity,
                'clear_sky_ratio' => null,
            ];
        }

        if ($solarElevation >= 10.0 && $solarRadiation !== null) {
            $clearSky = Calculations::clearSkyRadiation($solarElevation);
            $ratio = $clearSky > 0 ? round($solarRadiation / $clearSky, 2) : null;
            if ($ratio !== null) {
                $code = match (true) {
                    $ratio >= 0.75 => 'clear',
                    $ratio >= 0.40 => 'partly_cloudy',
                    default => 'cloudy',
                };

                return [
                    'code' => $code,
                    'is_day' => true,
                    'estimated' => true,
                    'windy' => $windy,
                    'rain_intensity' => $intensity,
                    'clear_sky_ratio' => $ratio,
                ];
            }
        }

        return [
            'code' => $isDay ? 'day' : 'night',
            'is_day' => $isDay,
            'estimated' => false,
            'windy' => $windy,
            'rain_intensity' => $intensity,
            'clear_sky_ratio' => $ratio,
        ];
    }
}
