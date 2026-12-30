<?php

declare(strict_types=1);

namespace Meteo\Support;

/**
 * Server-side SVG sparkline paths (no JavaScript needed for first paint).
 * Missing values break the line instead of being drawn as zero.
 */
final class Sparkline
{
    /**
     * @param list<float|null> $values
     * @return array{line: string, area: string, min: ?float, max: ?float}
     */
    public static function paths(array $values, float $width = 120.0, float $height = 32.0, float $padding = 2.0): array
    {
        $numbers = array_values(array_filter($values, static fn (?float $v): bool => $v !== null));
        if (count($numbers) < 2) {
            return ['line' => '', 'area' => '', 'min' => $numbers[0] ?? null, 'max' => $numbers[0] ?? null];
        }

        $min = min($numbers);
        $max = max($numbers);
        $span = $max - $min ?: 1.0;
        $count = count($values);
        $step = $count > 1 ? ($width - 2 * $padding) / ($count - 1) : 0.0;

        $line = '';
        $area = '';
        $segmentStartX = null;
        $lastX = null;
        $drawing = false;

        foreach ($values as $i => $value) {
            $x = round($padding + $i * $step, 2);
            if ($value === null) {
                if ($drawing && $segmentStartX !== null) {
                    $area .= sprintf('L%s,%s L%s,%sZ ', $lastX, $height, $segmentStartX, $height);
                }
                $drawing = false;
                continue;
            }
            $y = round($height - $padding - (($value - $min) / $span) * ($height - 2 * $padding), 2);
            if (!$drawing) {
                $line .= sprintf('M%s,%s ', $x, $y);
                $area .= sprintf('M%s,%s L%s,%s ', $x, $height, $x, $y);
                $segmentStartX = $x;
                $drawing = true;
            } else {
                $line .= sprintf('L%s,%s ', $x, $y);
                $area .= sprintf('L%s,%s ', $x, $y);
            }
            $lastX = $x;
        }
        if ($drawing && $segmentStartX !== null) {
            $area .= sprintf('L%s,%s L%s,%sZ', $lastX, $height, $segmentStartX, $height);
        }

        return ['line' => trim($line), 'area' => trim($area), 'min' => $min, 'max' => $max];
    }
}
