<?php

declare(strict_types=1);

namespace Meteo\Tests\Unit;

use Meteo\Http\ApiException;
use Meteo\Services\DateRange;
use PHPUnit\Framework\TestCase;

final class DateRangeTest extends TestCase
{
    private \DateTimeZone $tz;

    protected function setUp(): void
    {
        $this->tz = new \DateTimeZone('Europe/Madrid');
    }

    private function resolve(string $preset, string $nowUtc, ?string $from = null, ?string $to = null): DateRange
    {
        return DateRange::resolve($preset, $from, $to, $this->tz, new \DateTimeImmutable($nowUtc));
    }

    public function testTodayIsALocalDay(): void
    {
        // 23:30 UTC on 14 July is already 15 July in Madrid (UTC+2).
        $r = $this->resolve('today', '2026-07-14T23:30:00Z');
        self::assertSame('2026-07-15T00:00:00+02:00', $r->from->setTimezone($this->tz)->format(DATE_ATOM));
        self::assertSame('2026-07-16T00:00:00+02:00', $r->to->setTimezone($this->tz)->format(DATE_ATOM));
        self::assertSame(86400, $r->seconds());
    }

    public function testDstDaysHave23And25Hours(): void
    {
        self::assertSame(23 * 3600, $this->resolve('today', '2026-03-29T10:00:00Z')->seconds());
        self::assertSame(25 * 3600, $this->resolve('today', '2026-10-25T10:00:00Z')->seconds());
    }

    public function testRollingRanges(): void
    {
        $r = $this->resolve('24h', '2026-07-14T12:00:00Z');
        self::assertSame(86400, $r->seconds());
        self::assertSame('2026-07-14T12:00:00+00:00', $r->to->format(DATE_ATOM));
    }

    public function testWeekStartsOnMonday(): void
    {
        // Sunday 19 July 2026.
        $r = $this->resolve('this_week', '2026-07-19T10:00:00Z');
        self::assertSame('2026-07-13', $r->from->setTimezone($this->tz)->format('Y-m-d'));
        self::assertSame('Mon', $r->from->setTimezone($this->tz)->format('D'));
    }

    public function testLastMonthAndYear(): void
    {
        $r = $this->resolve('last_month', '2026-03-31T10:00:00Z');
        self::assertSame('2026-02-01', $r->from->setTimezone($this->tz)->format('Y-m-d'));
        self::assertSame('2026-03-01', $r->to->setTimezone($this->tz)->format('Y-m-d'));

        $r = $this->resolve('last_year', '2026-07-14T10:00:00Z');
        self::assertSame('2025-01-01', $r->from->setTimezone($this->tz)->format('Y-m-d'));
    }

    public function testCustomDateOnlyIsInclusive(): void
    {
        $r = $this->resolve('custom', '2026-07-14T10:00:00Z', '2026-07-01', '2026-07-03');
        self::assertSame('2026-07-01T00:00:00+02:00', $r->from->format(DATE_ATOM));
        self::assertSame('2026-07-04T00:00:00+02:00', $r->to->format(DATE_ATOM));
    }

    public function testCustomLocalDateTime(): void
    {
        $r = $this->resolve('custom', '2026-07-14T10:00:00Z', '2026-07-01T06:30', '2026-07-01T18:00');
        self::assertSame('2026-07-01T04:30:00+00:00', $r->from->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM));
    }

    public function testInvalidInputIsRejected(): void
    {
        foreach ([
            ['bogus', null, null],
            ['custom', '2026-07-05', '2026-07-01'],
            ['custom', '2026-02-30', '2026-03-01'],
            ['custom', 'yesterday', '2026-03-01'],
            ['custom', null, '2026-03-01'],
        ] as [$preset, $from, $to]) {
            try {
                $this->resolve($preset, '2026-07-14T10:00:00Z', $from, $to);
                self::fail("accepted {$preset} {$from} {$to}");
            } catch (ApiException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
