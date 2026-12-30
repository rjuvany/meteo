<?php

declare(strict_types=1);

namespace Meteo\Weather;

/**
 * Allowlisted aggregation intervals.
 *
 * Sub-daily buckets are aligned in UTC with date_bin(); because
 * Europe/Madrid offsets are whole hours, they coincide with local
 * boundaries. Daily and longer buckets are truncated in local time.
 */
final class Intervals
{
    /** @var array<string, array{seconds: int, sql: ?string, local: ?string}> */
    private const array DEFINITIONS = [
        'raw' => ['seconds' => 0, 'sql' => null, 'local' => null],
        '5m' => ['seconds' => 300, 'sql' => '5 minutes', 'local' => null],
        '15m' => ['seconds' => 900, 'sql' => '15 minutes', 'local' => null],
        '30m' => ['seconds' => 1800, 'sql' => '30 minutes', 'local' => null],
        '1h' => ['seconds' => 3600, 'sql' => '1 hour', 'local' => null],
        '1d' => ['seconds' => 86400, 'sql' => null, 'local' => 'day'],
        '1w' => ['seconds' => 604800, 'sql' => null, 'local' => 'week'],
        '1M' => ['seconds' => 2629746, 'sql' => null, 'local' => 'month'],
        '1y' => ['seconds' => 31556952, 'sql' => null, 'local' => 'year'],
    ];

    /** Order used for automatic selection. */
    private const array AUTO_ORDER = ['raw', '5m', '15m', '30m', '1h', '1d', '1w', '1M', '1y'];

    public static function exists(string $interval): bool
    {
        return isset(self::DEFINITIONS[$interval]);
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    /** @return array{seconds: int, sql: ?string, local: ?string} */
    public static function get(string $interval): array
    {
        return self::DEFINITIONS[$interval] ?? throw new \InvalidArgumentException('Unknown interval ' . $interval);
    }

    /**
     * Estimated number of points for a range.
     */
    public static function estimatePoints(string $interval, int $rangeSeconds, int $rawStepSeconds): int
    {
        $seconds = self::DEFINITIONS[$interval]['seconds'] ?: $rawStepSeconds;

        return (int) ceil($rangeSeconds / max(1, $seconds));
    }

    /**
     * Smallest interval producing at most $maxPoints points.
     */
    public static function auto(int $rangeSeconds, int $maxPoints, int $rawStepSeconds): string
    {
        foreach (self::AUTO_ORDER as $interval) {
            // Raw data is only chosen for short ranges (≤ 2 days).
            if ($interval === 'raw' && $rangeSeconds > 2 * 86400) {
                continue;
            }
            if (self::estimatePoints($interval, $rangeSeconds, $rawStepSeconds) <= $maxPoints) {
                return $interval;
            }
        }

        return '1y';
    }
}
