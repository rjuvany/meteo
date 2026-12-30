<?php

declare(strict_types=1);

namespace Meteo\Weather;

use Meteo\Models\Measurement;

/**
 * Fills derived values and records which ones were calculated.
 *
 * - dew_point and feels_like reported by the station are kept as measured;
 *   they are only calculated when missing.
 * - heat_index and wind_chill are always calculated, and only within their
 *   applicability limits (NULL otherwise).
 */
final class DerivedValues
{
    public function apply(Measurement $m): void
    {
        $t = $m->float('outdoor_temperature');
        $rh = $m->float('outdoor_humidity');
        $wind = $m->float('wind_speed');

        if (!$m->has('dew_point')) {
            $m->set('dew_point', self::round(Calculations::dewPoint($t, $rh)), true);
        }

        $m->set('heat_index', self::round(Calculations::heatIndex($t, $rh)), true);
        $m->set('wind_chill', self::round(Calculations::windChill($t, $wind)), true);

        if (!$m->has('feels_like')) {
            $m->set('feels_like', self::round(Calculations::feelsLike($t, $rh, $wind)), true);
        }
    }

    private static function round(?float $value): ?float
    {
        return $value === null ? null : round($value, 2);
    }
}
