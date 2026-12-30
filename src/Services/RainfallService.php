<?php

declare(strict_types=1);

namespace Meteo\Services;

use Meteo\Repositories\MeasurementRepository;
use Meteo\Weather\RainfallCalculator;

/**
 * Recomputes rainfall_increment for a time range from stored counters.
 * Safe to run repeatedly (idempotent); needed whenever rows are inserted
 * out of order (history import, backfill).
 */
final class RainfallService
{
    /** Increments above this rate (mm/h equivalent) are flagged as implausible. */
    private const float MAX_PLAUSIBLE_RATE = 300.0;

    public function __construct(
        private readonly MeasurementRepository $measurements,
        private readonly RainfallCalculator $calculator,
    ) {
    }

    /** @return int rows updated */
    public function recompute(int $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $updated = 0;
        $chunkStart = $from;

        // Process in 31-day chunks to bound memory.
        while ($chunkStart <= $to) {
            $chunkEnd = min($to, $chunkStart->modify('+31 days'));
            $previous = $this->measurements->previousRainCounters($stationId, $chunkStart);
            $rows = $this->measurements->rainCounters($stationId, $chunkStart, $chunkEnd);
            $results = $this->calculator->increments($rows, $previous);
            $prevAt = $previous['measured_at'] ?? null;

            foreach ($rows as $i => $row) {
                $result = $results[$i];
                $flags = $row['flags'];
                unset($flags['rainfall_increment']);

                if ($result['spans_gap']) {
                    $flags['rainfall_increment'] = 'spans_gap';
                }
                if ($result['increment'] !== null && $prevAt !== null) {
                    $hours = max(1, $row['measured_at']->getTimestamp() - $prevAt->getTimestamp()) / 3600.0;
                    if ($result['increment'] / $hours > self::MAX_PLAUSIBLE_RATE && $result['increment'] > 5.0) {
                        $flags['rainfall_increment'] = 'out_of_range';
                    }
                }

                $changed = self::differs($row['increment'], $result['increment']) || $flags != $row['flags'];
                if ($changed) {
                    $this->measurements->updateRainIncrement($row['id'], $result['increment'], $flags);
                    $updated++;
                }

                if (array_filter($row['counters'], static fn (?float $v): bool => $v !== null) !== []) {
                    $prevAt = $row['measured_at'];
                }
            }

            $chunkStart = $chunkEnd->modify('+1 second');
        }

        return $updated;
    }

    private static function differs(?float $a, ?float $b): bool
    {
        if ($a === null || $b === null) {
            return $a !== $b;
        }

        return abs($a - $b) > 0.001;
    }
}
