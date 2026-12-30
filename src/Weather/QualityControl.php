<?php

declare(strict_types=1);

namespace Meteo\Weather;

use Meteo\Models\Measurement;

/**
 * Flags physically implausible or inconsistent values. Values are kept as
 * reported; flags are stored in quality_flags so charts and statistics can
 * show or exclude them, and nothing is silently deleted.
 */
final class QualityControl
{
    /** Plausible limits for station counters not covered by Metrics. */
    private const array EXTRA_LIMITS = [
        'rainfall_event' => [0.0, 2000.0],
        'rainfall_hourly' => [0.0, 300.0],
        'rainfall_daily' => [0.0, 1000.0],
        'rainfall_weekly' => [0.0, 2000.0],
        'rainfall_monthly' => [0.0, 3000.0],
        'rainfall_yearly' => [0.0, 10000.0],
        'lightning_distance' => [0.0, 50.0],
        'lightning_count' => [0.0, 100000.0],
    ];

    public function check(Measurement $m): void
    {
        foreach ($m->values() as $column => $value) {
            if ($value === null) {
                continue;
            }
            [$min, $max] = $this->limits($column);
            if ($min !== null && ($value < $min || $value > $max)) {
                $m->flag($column, 'out_of_range');
            }
        }

        $temperature = $m->float('outdoor_temperature');
        $dewPoint = $m->float('dew_point');
        if ($temperature !== null && $dewPoint !== null && $dewPoint > $temperature + 0.5) {
            $m->flag('dew_point', 'above_temperature');
        }

        $speed = $m->float('wind_speed');
        $gust = $m->float('wind_gust');
        if ($speed !== null && $gust !== null && $gust + 0.5 < $speed) {
            $m->flag('wind_gust', 'below_wind_speed');
        }

        if ($m->float('pressure_relative') !== null && $m->float('pressure_absolute') !== null
            && $m->float('pressure_absolute') > $m->float('pressure_relative') + 5.0) {
            // Absolute (station) pressure above sea-level pressure only below sea level.
            $m->flag('pressure_absolute', 'above_relative');
        }
    }

    /**
     * Flags a value that jumps implausibly from the previous observation.
     */
    public function checkStep(Measurement $current, ?Measurement $previous, int $gapSeconds): void
    {
        if ($previous === null || $gapSeconds <= 0 || $gapSeconds > 1800) {
            return;
        }
        $limits = [
            'outdoor_temperature' => 8.0,   // °C within up to 30 min
            'outdoor_humidity' => 40.0,
            'pressure_relative' => 6.0,
        ];
        foreach ($limits as $column => $limit) {
            $a = $current->float($column);
            $b = $previous->float($column);
            if ($a !== null && $b !== null && abs($a - $b) > $limit) {
                $current->flag($column, 'step_change');
            }
        }
    }

    /** @return array{0: ?float, 1: ?float} */
    private function limits(string $column): array
    {
        if (isset(self::EXTRA_LIMITS[$column])) {
            return self::EXTRA_LIMITS[$column];
        }
        $metric = Metrics::forColumn($column);
        if ($metric === null) {
            return [null, null];
        }
        $definition = Metrics::get($metric);

        return [$definition['min'], $definition['max']];
    }
}
