<?php

declare(strict_types=1);

namespace Meteo\Weather;

/**
 * Converts values reported in any supported unit into the application's
 * normalised metric units (°C, hPa, km/h, mm, mm/h, W/m², km).
 *
 * Unit strings are matched leniently because Ecowitt mixes symbols
 * ("℃", "°C", "mm/hr", "W/m²"...). Unknown units return null so a value
 * is never stored in the wrong unit.
 */
final class UnitConverter
{
    /** Approximate conversion used by Ecowitt consoles for lux → W/m² (sunlight). */
    public const float LUX_PER_WM2 = 126.7;

    public static function normalizeUnit(string $unit): string
    {
        $u = mb_strtolower(trim($unit));
        $u = str_replace(['℃', '℉', 'º', ' ', '²', '³', 'μ'], ['°c', '°f', '°', '', '2', '3', 'µ'], $u);

        return $u;
    }

    public static function temperature(float $value, string $unit): ?float
    {
        return match (self::normalizeUnit($unit)) {
            '°c', 'c', 'degc', 'celsius', '' => $value,
            '°f', 'f', 'degf', 'fahrenheit' => ($value - 32.0) * 5.0 / 9.0,
            'k', 'kelvin' => $value - 273.15,
            default => null,
        };
    }

    public static function pressure(float $value, string $unit): ?float
    {
        return match (self::normalizeUnit($unit)) {
            'hpa', 'mbar', 'mb', '' => $value,
            'kpa' => $value * 10.0,
            'pa' => $value / 100.0,
            'inhg' => $value * 33.8638866667,
            'mmhg' => $value * 1.33322387415,
            default => null,
        };
    }

    public static function speed(float $value, string $unit): ?float
    {
        return match (self::normalizeUnit($unit)) {
            'km/h', 'kmh', 'kph', '' => $value,
            'm/s', 'ms' => $value * 3.6,
            'mph' => $value * 1.609344,
            'knots', 'knot', 'kn', 'kt', 'kts' => $value * 1.852,
            'fpm', 'ft/min' => $value * 0.018288,
            default => null,
        };
    }

    public static function rainfall(float $value, string $unit): ?float
    {
        return match (self::normalizeUnit($unit)) {
            'mm', '' => $value,
            'in', 'inch', 'inches', '"' => $value * 25.4,
            'cm' => $value * 10.0,
            default => null,
        };
    }

    public static function rainRate(float $value, string $unit): ?float
    {
        return match (self::normalizeUnit($unit)) {
            'mm/hr', 'mm/h', 'mm', '' => $value,
            'in/hr', 'in/h', 'in', 'inch/hr' => $value * 25.4,
            default => null,
        };
    }

    /**
     * @return array{0: ?float, 1: bool} [value in W/m², estimated?]
     */
    public static function solar(float $value, string $unit): array
    {
        return match (self::normalizeUnit($unit)) {
            'w/m2', 'w/m^2', 'wm2', '' => [$value, false],
            'lux', 'lx' => [$value / self::LUX_PER_WM2, true],
            'klux' => [$value * 1000.0 / self::LUX_PER_WM2, true],
            'fc' => [$value * 10.7639 / self::LUX_PER_WM2, true],
            default => [null, false],
        };
    }

    public static function distance(float $value, string $unit): ?float
    {
        return match (self::normalizeUnit($unit)) {
            'km', '' => $value,
            'mi', 'mile', 'miles' => $value * 1.609344,
            'm' => $value / 1000.0,
            default => null,
        };
    }

    /** Units that need no conversion (%, ppm, µg/m³, dimensionless, degrees). */
    public static function passthrough(float $value, string $unit, string $expected): ?float
    {
        $u = self::normalizeUnit($unit);
        $e = self::normalizeUnit($expected);
        if ($u === '' || $u === $e) {
            return $value;
        }
        $aliases = ['ug/m3' => 'µg/m3', 'µg/m3' => 'µg/m3', 'deg' => '°', 'degree' => '°'];

        return ($aliases[$u] ?? $u) === ($aliases[$e] ?? $e) ? $value : null;
    }
}
