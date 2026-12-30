<?php

declare(strict_types=1);

namespace Meteo\Support;

/**
 * SVG path of the lit part of the Moon for a phase (0 = new, 0.5 = full),
 * drawn on a disc of radius 40 centred at (50, 50). Northern-hemisphere
 * orientation: waxing Moon is lit on the right.
 */
final class MoonShape
{
    public static function path(float $phase, float $cx = 50.0, float $cy = 50.0, float $r = 40.0): string
    {
        $phase = fmod(fmod($phase, 1.0) + 1.0, 1.0);
        $top = sprintf('%s %s', $cx, $cy - $r);
        $bottom = sprintf('%s %s', $cx, $cy + $r);

        // Terminator ellipse x-radius: cos(2π·phase) scales from r (new/full) to 0 (quarters).
        $k = cos(2 * M_PI * $phase);
        $rx = round(abs($k) * $r, 3);

        if ($phase <= 0.5) {
            // Waxing: right half lit; terminator bulges right (crescent) or left (gibbous).
            $outer = sprintf('A %s %s 0 0 1 %s', $r, $r, $bottom);
            $inner = sprintf('A %s %s 0 0 %d %s', $rx, $r, $k > 0 ? 0 : 1, $top);
        } else {
            // Waning: left half lit.
            $outer = sprintf('A %s %s 0 0 0 %s', $r, $r, $bottom);
            $inner = sprintf('A %s %s 0 0 %d %s', $rx, $r, $k > 0 ? 1 : 0, $top);
        }

        return sprintf('M %s %s %s Z', $top, $outer, $inner);
    }
}
