<?php

declare(strict_types=1);

namespace Meteo\Tests\Unit;

use Meteo\Weather\RainfallCalculator;
use PHPUnit\Framework\TestCase;

final class RainfallCalculatorTest extends TestCase
{
    private RainfallCalculator $calc;
    private \DateTimeZone $tz;

    protected function setUp(): void
    {
        $this->tz = new \DateTimeZone('Europe/Madrid');
        $this->calc = new RainfallCalculator($this->tz, 1800);
    }

    /** @param array<string, ?float> $counters */
    private function row(string $local, array $counters): array
    {
        return ['measured_at' => new \DateTimeImmutable($local, $this->tz), 'counters' => $counters];
    }

    public function testIncrementFromDailyCounter(): void
    {
        $r = $this->calc->increment(
            $this->row('2026-05-10 10:00', ['rainfall_daily' => 1.2]),
            $this->row('2026-05-10 10:05', ['rainfall_daily' => 1.8]),
        );
        self::assertSame(0.6, $r['increment']);
        self::assertFalse($r['reset']);
        self::assertFalse($r['spans_gap']);
    }

    public function testYearlyCounterPreferred(): void
    {
        $r = $this->calc->increment(
            $this->row('2026-05-10 10:00', ['rainfall_yearly' => 300.0, 'rainfall_daily' => 1.0]),
            $this->row('2026-05-10 10:05', ['rainfall_yearly' => 300.4, 'rainfall_daily' => 9.9]),
        );
        self::assertSame(0.4, $r['increment']);
    }

    public function testDailyResetAtLocalMidnight(): void
    {
        $r = $this->calc->increment(
            $this->row('2026-05-10 23:55', ['rainfall_daily' => 12.0]),
            $this->row('2026-05-11 00:05', ['rainfall_daily' => 0.4]),
        );
        self::assertSame(0.4, $r['increment']);
        self::assertTrue($r['reset']);
    }

    public function testUnexpectedCounterResetIsNotNegative(): void
    {
        // Console restart mid-day: counter drops to 0.2.
        $r = $this->calc->increment(
            $this->row('2026-05-10 12:00', ['rainfall_daily' => 5.0]),
            $this->row('2026-05-10 12:05', ['rainfall_daily' => 0.2]),
        );
        self::assertSame(0.2, $r['increment']);
        self::assertTrue($r['reset']);
    }

    public function testSmallJitterIsZeroNotReset(): void
    {
        $r = $this->calc->increment(
            $this->row('2026-05-10 12:00', ['rainfall_daily' => 5.0]),
            $this->row('2026-05-10 12:05', ['rainfall_daily' => 4.98]),
        );
        self::assertSame(0.0, $r['increment']);
        self::assertFalse($r['reset']);
    }

    public function testMissingCounterIsNullNotZero(): void
    {
        $r = $this->calc->increment(
            $this->row('2026-05-10 12:00', ['rainfall_daily' => 5.0]),
            $this->row('2026-05-10 12:05', ['rainfall_daily' => null]),
        );
        self::assertNull($r['increment']);

        self::assertNull($this->calc->increment(null, $this->row('2026-05-10 12:05', ['rainfall_daily' => 1.0]))['increment']);
    }

    public function testGapIsFlagged(): void
    {
        $r = $this->calc->increment(
            $this->row('2026-05-10 08:00', ['rainfall_daily' => 1.0]),
            $this->row('2026-05-10 12:00', ['rainfall_daily' => 6.0]),
        );
        self::assertSame(5.0, $r['increment']);
        self::assertTrue($r['spans_gap']);
    }

    public function testDailyResetAcrossDstChange(): void
    {
        // 2026-10-25: clocks go back at 03:00 CEST → 02:00 CET (local day has 25 h).
        $r = $this->calc->increment(
            $this->row('2026-10-25 23:58', ['rainfall_daily' => 3.0]),
            $this->row('2026-10-26 00:03', ['rainfall_daily' => 0.0]),
        );
        self::assertTrue($r['reset']);
        self::assertSame(0.0, $r['increment']);

        // Within the repeated hour the local date does not change: no reset.
        $before = ['measured_at' => new \DateTimeImmutable('2026-10-25T00:55:00Z'), 'counters' => ['rainfall_daily' => 1.0]];
        $after = ['measured_at' => new \DateTimeImmutable('2026-10-25T01:05:00Z'), 'counters' => ['rainfall_daily' => 1.2]];
        $r = $this->calc->increment($before, $after);
        self::assertFalse($r['reset']);
        self::assertSame(0.2, $r['increment']);
    }

    public function testIncrementsSequenceSkipsRowsWithoutCounters(): void
    {
        $rows = [
            $this->row('2026-05-10 10:00', ['rainfall_daily' => 1.0]),
            $this->row('2026-05-10 10:05', ['rainfall_daily' => null]),
            $this->row('2026-05-10 10:10', ['rainfall_daily' => 1.5]),
        ];
        $results = $this->calc->increments($rows);
        self::assertNull($results[0]['increment']);
        self::assertNull($results[1]['increment']);
        self::assertSame(0.5, $results[2]['increment']);
        // Never summing counters: total of increments equals the counter difference.
        self::assertSame(0.5, array_sum(array_map(static fn (array $r): float => $r['increment'] ?? 0.0, $results)));
    }
}
