<?php

declare(strict_types=1);

namespace Meteo\Weather;

/**
 * Meteorological formulas. All inputs and outputs use normalised units
 * (°C, %, km/h, hPa). Formulas and applicability limits are documented in
 * docs/calculations.md.
 */
final class Calculations
{
    /** Magnus coefficients (Alduchov & Eskridge 1996), valid −40…50 °C. */
    private const float MAGNUS_B = 17.625;
    private const float MAGNUS_C = 243.04;

    /** Dew point from temperature and relative humidity (Magnus formula). */
    public static function dewPoint(?float $temperature, ?float $humidity): ?float
    {
        if ($temperature === null || $humidity === null || $humidity <= 0.0 || $humidity > 100.0) {
            return null;
        }
        $alpha = log($humidity / 100.0) + (self::MAGNUS_B * $temperature) / (self::MAGNUS_C + $temperature);

        return (self::MAGNUS_C * $alpha) / (self::MAGNUS_B - $alpha);
    }

    /**
     * Heat index (US NWS: Steadman simple formula, Rothfusz regression with
     * adjustments). Returns null outside its applicability range
     * (T < 26.7 °C / 80 °F or RH < 40 %).
     */
    public static function heatIndex(?float $temperature, ?float $humidity): ?float
    {
        if ($temperature === null || $humidity === null || $temperature < 26.7 || $humidity < 40.0 || $humidity > 100.0) {
            return null;
        }

        $t = $temperature * 9.0 / 5.0 + 32.0;
        $rh = $humidity;

        $simple = 0.5 * ($t + 61.0 + (($t - 68.0) * 1.2) + ($rh * 0.094));
        if (($simple + $t) / 2.0 < 80.0) {
            $hi = $simple;
        } else {
            $hi = -42.379 + 2.04901523 * $t + 10.14333127 * $rh
                - 0.22475541 * $t * $rh - 0.00683783 * $t * $t
                - 0.05481717 * $rh * $rh + 0.00122874 * $t * $t * $rh
                + 0.00085282 * $t * $rh * $rh - 0.00000199 * $t * $t * $rh * $rh;

            if ($rh < 13.0 && $t >= 80.0 && $t <= 112.0) {
                $hi -= ((13.0 - $rh) / 4.0) * sqrt((17.0 - abs($t - 95.0)) / 17.0);
            } elseif ($rh > 85.0 && $t >= 80.0 && $t <= 87.0) {
                $hi += (($rh - 85.0) / 10.0) * ((87.0 - $t) / 5.0);
            }
        }

        return ($hi - 32.0) * 5.0 / 9.0;
    }

    /**
     * Wind chill (JAG/TI 2001, Environment Canada / US NWS). Applicable for
     * T ≤ 10 °C and wind speed > 4.8 km/h; null otherwise.
     */
    public static function windChill(?float $temperature, ?float $windSpeedKmh): ?float
    {
        if ($temperature === null || $windSpeedKmh === null || $temperature > 10.0 || $windSpeedKmh <= 4.8) {
            return null;
        }
        $v = $windSpeedKmh ** 0.16;

        return 13.12 + 0.6215 * $temperature - 11.37 * $v + 0.3965 * $temperature * $v;
    }

    /**
     * Feels-like temperature: wind chill when applicable, heat index when
     * applicable, otherwise the air temperature.
     */
    public static function feelsLike(?float $temperature, ?float $humidity, ?float $windSpeedKmh): ?float
    {
        if ($temperature === null) {
            return null;
        }

        return self::windChill($temperature, $windSpeedKmh)
            ?? self::heatIndex($temperature, $humidity)
            ?? $temperature;
    }

    /** Beaufort force from wind speed in km/h (WMO thresholds). */
    public static function beaufort(?float $windSpeedKmh): ?int
    {
        if ($windSpeedKmh === null || $windSpeedKmh < 0) {
            return null;
        }
        $limits = [1, 6, 12, 20, 29, 39, 50, 62, 75, 89, 103, 118];
        foreach ($limits as $force => $limit) {
            if ($windSpeedKmh < $limit) {
                return $force;
            }
        }

        return 12;
    }

    /** Index 0–15 of the 16-point compass rose for a direction in degrees. */
    public static function compassIndex(?float $degrees): ?int
    {
        if ($degrees === null) {
            return null;
        }
        $normalized = fmod(fmod($degrees, 360.0) + 360.0, 360.0);

        return (int) floor(($normalized + 11.25) / 22.5) % 16;
    }

    /**
     * Circular (vector) mean direction in degrees, or null when there are
     * no valid samples or the resultant is negligible (directions cancel).
     *
     * @param iterable<array{0: ?float, 1: ?float}|float|int|null> $samples
     *        Either plain directions or [direction, speed] pairs.
     */
    public static function circularMean(iterable $samples, float $calmThreshold = 0.0, bool $weightBySpeed = false): ?float
    {
        $sumSin = 0.0;
        $sumCos = 0.0;
        $count = 0;

        foreach ($samples as $sample) {
            if (is_array($sample)) {
                [$direction, $speed] = $sample + [null, null];
                if ($direction === null || ($speed !== null && $speed < $calmThreshold)) {
                    continue;
                }
                $weight = $weightBySpeed && $speed !== null ? (float) $speed : 1.0;
            } else {
                if ($sample === null) {
                    continue;
                }
                $direction = $sample;
                $weight = 1.0;
            }

            $radians = deg2rad((float) $direction);
            $sumSin += sin($radians) * $weight;
            $sumCos += cos($radians) * $weight;
            $count++;
        }

        if ($count === 0 || (abs($sumSin) < 1e-9 && abs($sumCos) < 1e-9)) {
            return null;
        }

        return fmod(rad2deg(atan2($sumSin, $sumCos)) + 360.0, 360.0);
    }

    /**
     * Pressure tendency over three hours, after the UK Met Office scale.
     *
     * @return array{trend: string, rate: string}|null trend: rising|steady|falling;
     *         rate: steady|slowly|normal|quickly|very_rapidly
     */
    public static function pressureTendency(?float $delta3h): ?array
    {
        if ($delta3h === null) {
            return null;
        }
        $abs = abs($delta3h);
        $rate = match (true) {
            $abs < 0.1 => 'steady',
            $abs < 1.6 => 'slowly',
            $abs < 3.6 => 'normal',
            $abs <= 6.0 => 'quickly',
            default => 'very_rapidly',
        };
        $trend = $rate === 'steady' ? 'steady' : ($delta3h > 0 ? 'rising' : 'falling');

        return ['trend' => $trend, 'rate' => $rate];
    }

    /** Temperature trend from the change over the last hour (±0.3 °C deadband). */
    public static function temperatureTrend(?float $delta1h): ?string
    {
        if ($delta1h === null) {
            return null;
        }

        return match (true) {
            $delta1h >= 0.3 => 'rising',
            $delta1h <= -0.3 => 'falling',
            default => 'steady',
        };
    }

    /**
     * Rainfall intensity class from rain rate (AEMET scale, mm/h).
     * none | light (≤2) | moderate (≤15) | heavy (≤30) | very_heavy (≤60) | torrential
     */
    public static function rainIntensity(?float $rateMmH): ?string
    {
        if ($rateMmH === null) {
            return null;
        }

        return match (true) {
            $rateMmH <= 0.0 => 'none',
            $rateMmH <= 2.0 => 'light',
            $rateMmH <= 15.0 => 'moderate',
            $rateMmH <= 30.0 => 'heavy',
            $rateMmH <= 60.0 => 'very_heavy',
            default => 'torrential',
        };
    }

    /** WHO UV index risk level: low | moderate | high | very_high | extreme. */
    public static function uvRisk(?float $uv): ?string
    {
        if ($uv === null) {
            return null;
        }
        $rounded = round($uv);

        return match (true) {
            $rounded <= 2 => 'low',
            $rounded <= 5 => 'moderate',
            $rounded <= 7 => 'high',
            $rounded <= 10 => 'very_high',
            default => 'extreme',
        };
    }

    /**
     * European Air Quality Index band for PM2.5 or PM10 (EEA, hourly
     * concentration bands in µg/m³).
     * good | fair | moderate | poor | very_poor | extremely_poor
     */
    public static function airQualityBand(?float $value, string $pollutant): ?string
    {
        if ($value === null) {
            return null;
        }
        $bands = match ($pollutant) {
            'pm25' => [10, 20, 25, 50, 75],
            'pm10' => [20, 40, 50, 100, 150],
            default => throw new \InvalidArgumentException('Unsupported pollutant ' . $pollutant),
        };
        $labels = ['good', 'fair', 'moderate', 'poor', 'very_poor'];
        foreach ($bands as $i => $limit) {
            if ($value <= $limit) {
                return $labels[$i];
            }
        }

        return 'extremely_poor';
    }

    /** Indoor CO2 guideline band: good (<800) | moderate (<1000) | poor (<1500) | bad. */
    public static function co2Band(?float $ppm): ?string
    {
        if ($ppm === null) {
            return null;
        }

        return match (true) {
            $ppm < 800 => 'good',
            $ppm < 1000 => 'moderate',
            $ppm < 1500 => 'poor',
            default => 'bad',
        };
    }

    /**
     * Theoretical clear-sky global horizontal irradiance (W/m²) using the
     * Haurwitz model: GHI = 1098 · cos(z) · exp(−0.059 / cos(z)).
     */
    public static function clearSkyRadiation(float $solarElevationDeg): float
    {
        if ($solarElevationDeg <= 0.0) {
            return 0.0;
        }
        $cosZ = sin(deg2rad($solarElevationDeg));

        return 1098.0 * $cosZ * exp(-0.059 / $cosZ);
    }
}
