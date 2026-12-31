<?php

declare(strict_types=1);

namespace Meteo\Weather\OpenMeteo;

/**
 * WMO weather interpretation codes as documented by Open-Meteo.
 * Labels are the "forecast_condition.*" strings; icons are sprite names.
 */
final class WmoCode
{
    private const array CODES = [
        0 => ['clear', 'sun'],
        1 => ['mainly_clear', 'sun'],
        2 => ['partly_cloudy', 'cloud-sun'],
        3 => ['overcast', 'cloud'],
        45 => ['fog', 'cloud-fog'],
        48 => ['rime_fog', 'cloud-fog'],
        51 => ['drizzle_light', 'cloud-drizzle'],
        53 => ['drizzle', 'cloud-drizzle'],
        55 => ['drizzle_dense', 'cloud-drizzle'],
        56 => ['freezing_drizzle', 'cloud-drizzle'],
        57 => ['freezing_drizzle', 'cloud-drizzle'],
        61 => ['rain_light', 'cloud-drizzle'],
        63 => ['rain', 'cloud-rain'],
        65 => ['rain_heavy', 'cloud-rain-wind'],
        66 => ['freezing_rain', 'cloud-rain'],
        67 => ['freezing_rain', 'cloud-rain'],
        71 => ['snow_light', 'cloud-snow'],
        73 => ['snow', 'cloud-snow'],
        75 => ['snow_heavy', 'cloud-snow'],
        77 => ['snow_grains', 'cloud-snow'],
        80 => ['showers_light', 'cloud-rain'],
        81 => ['showers', 'cloud-rain'],
        82 => ['showers_violent', 'cloud-rain-wind'],
        85 => ['snow_showers', 'cloud-snow'],
        86 => ['snow_showers_heavy', 'cloud-snow'],
        95 => ['thunderstorm', 'cloud-lightning'],
        96 => ['thunderstorm_hail', 'cloud-lightning'],
        97 => ['thunderstorm_heavy', 'cloud-lightning'],
        99 => ['thunderstorm_hail', 'cloud-lightning'],
    ];

    /** @return list<int> */
    public static function codes(): array
    {
        return array_keys(self::CODES);
    }

    public static function condition(?int $code): string
    {
        return self::CODES[$code ?? -1][0] ?? 'unknown';
    }

    public static function icon(?int $code): string
    {
        return self::CODES[$code ?? -1][1] ?? 'minus';
    }
}
