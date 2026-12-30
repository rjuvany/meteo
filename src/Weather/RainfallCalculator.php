<?php

declare(strict_types=1);

namespace Meteo\Weather;

/**
 * Derives per-observation rainfall increments from the station's
 * cumulative counters. Counters are never summed.
 *
 * Counter preference: yearly → monthly → daily (whichever both
 * observations share). The weekly counter is not used because the
 * console's first day of the week is not reported. Rules:
 *  - current ≥ previous: increment = current − previous
 *  - current < previous by less than the jitter tolerance: increment = 0
 *  - current < previous otherwise, or the counter period changed
 *    (new local day/month): the counter was reset, so the
 *    increment is the current value (rain since the reset)
 *  - no comparable previous counter: increment unknown (NULL), never 0
 */
final class RainfallCalculator
{
    private const float JITTER = 0.05;   // mm

    private const array COUNTERS = ['rainfall_yearly', 'rainfall_monthly', 'rainfall_daily'];

    public function __construct(
        private readonly \DateTimeZone $timezone,
        private readonly int $gapThresholdSeconds = 1800,
    ) {
    }

    /**
     * @param list<array{id?: int|string, measured_at: \DateTimeImmutable, counters: array<string, ?float>}> $rows
     *        Observations sorted by time ascending. The first row is context
     *        only: its increment is computed only if $previous is given.
     * @param array{measured_at: \DateTimeImmutable, counters: array<string, ?float>}|null $previous
     *        Last observation before $rows that carries any counter.
     * @return list<array{increment: ?float, spans_gap: bool, reset: bool}> One result per row.
     */
    public function increments(array $rows, ?array $previous = null): array
    {
        $results = [];
        $last = $previous;

        foreach ($rows as $row) {
            $results[] = $this->increment($last, $row);
            if ($this->hasAnyCounter($row['counters'])) {
                $last = $row;
            }
        }

        return $results;
    }

    /**
     * @param array{measured_at: \DateTimeImmutable, counters: array<string, ?float>}|null $previous
     * @param array{measured_at: \DateTimeImmutable, counters: array<string, ?float>} $current
     * @return array{increment: ?float, spans_gap: bool, reset: bool}
     */
    public function increment(?array $previous, array $current): array
    {
        if ($previous === null) {
            return ['increment' => null, 'spans_gap' => false, 'reset' => false];
        }

        $gap = $current['measured_at']->getTimestamp() - $previous['measured_at']->getTimestamp();
        if ($gap <= 0) {
            return ['increment' => null, 'spans_gap' => false, 'reset' => false];
        }

        foreach (self::COUNTERS as $counter) {
            $now = $current['counters'][$counter] ?? null;
            $before = $previous['counters'][$counter] ?? null;
            if ($now === null || $before === null) {
                continue;
            }

            $periodChanged = $this->periodKey($counter, $previous['measured_at'])
                !== $this->periodKey($counter, $current['measured_at']);

            if ($periodChanged) {
                $increment = $now;
                $reset = true;
            } elseif ($now >= $before) {
                $increment = $now - $before;
                $reset = false;
            } elseif ($before - $now < self::JITTER) {
                $increment = 0.0;
                $reset = false;
            } else {
                $increment = $now;
                $reset = true;
            }

            return [
                'increment' => round(max(0.0, $increment), 2),
                'spans_gap' => $gap > $this->gapThresholdSeconds,
                'reset' => $reset,
            ];
        }

        return ['increment' => null, 'spans_gap' => false, 'reset' => false];
    }

    /** @param array<string, ?float> $counters */
    private function hasAnyCounter(array $counters): bool
    {
        foreach (self::COUNTERS as $counter) {
            if (($counters[$counter] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Calendar period of a counter in station-local time. The yearly
     * counter is compared by value only (its reset month is configurable
     * on the console), so it has no fixed period key.
     */
    private function periodKey(string $counter, \DateTimeImmutable $at): string
    {
        $local = $at->setTimezone($this->timezone);

        return match ($counter) {
            'rainfall_daily' => $local->format('Y-m-d'),
            'rainfall_monthly' => $local->format('Y-m'),
            default => 'static',
        };
    }
}
