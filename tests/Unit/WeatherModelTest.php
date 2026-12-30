<?php

declare(strict_types=1);

namespace Meteo\Tests\Unit;

use Meteo\Models\Measurement;
use Meteo\Weather\Astronomy;
use Meteo\Weather\Intervals;
use Meteo\Weather\Metrics;
use Meteo\Weather\QualityControl;
use PHPUnit\Framework\TestCase;

final class WeatherModelTest extends TestCase
{
    public function testQualityControlFlagsButKeepsValues(): void
    {
        $m = new Measurement(new \DateTimeImmutable('2026-07-14T12:00:00Z'));
        $m->set('outdoor_temperature', 85.0);
        $m->set('outdoor_humidity', 50.0);
        $m->set('wind_speed', 30.0);
        $m->set('wind_gust', 10.0);

        (new QualityControl())->check($m);

        self::assertSame(85.0, $m->get('outdoor_temperature'), 'implausible values are kept');
        self::assertArrayHasKey('outdoor_temperature', $m->flags());
        self::assertArrayHasKey('wind_gust', $m->flags());
        self::assertArrayNotHasKey('outdoor_humidity', $m->flags());
    }

    public function testQualityControlAcceptsPlausibleValues(): void
    {
        $m = new Measurement(new \DateTimeImmutable('2026-07-14T12:00:00Z'));
        $m->set('outdoor_temperature', 24.0);
        $m->set('dew_point', 15.0);
        $m->set('pressure_relative', 1015.0);
        $m->set('pressure_absolute', 1013.8);
        (new QualityControl())->check($m);
        self::assertSame([], $m->flags());
    }

    public function testMetricAllowlist(): void
    {
        self::assertContains('outdoor_temperature', Metrics::names());
        self::assertContains('rainfall', Metrics::names());
        self::assertSame('sum', Metrics::get('rainfall')['aggregation']);
        self::assertNotContains('raw_payload', Metrics::names());
    }

    public function testAutoIntervalRespectsPointLimit(): void
    {
        $day = 86400;
        self::assertSame('raw', Intervals::auto($day, 1000, 300));
        $year = Intervals::auto(365 * $day, 1000, 300);
        self::assertContains($year, ['1d', '1w']);
        self::assertLessThanOrEqual(1000, Intervals::estimatePoints($year, 365 * $day, 300));
        self::assertFalse(Intervals::exists('7s'));
        self::assertTrue(Intervals::exists('1h'));
    }

    public function testMoonPhase(): void
    {
        // New moon: 2026-01-18 19:52 UTC; full moon: 2026-02-01 22:09 UTC.
        $new = Astronomy::moon(new \DateTimeImmutable('2026-01-18T19:52:00Z'));
        $full = Astronomy::moon(new \DateTimeImmutable('2026-02-01T22:09:00Z'));
        self::assertLessThan(0.03, $new['illumination']);
        self::assertGreaterThan(0.97, $full['illumination']);
    }

    public function testSunTimesForCalella(): void
    {
        $astro = new Astronomy(41.6136, 2.6564, new \DateTimeZone('Europe/Madrid'));
        $sun = $astro->sun(new \DateTimeImmutable('2026-06-21 12:00', new \DateTimeZone('Europe/Madrid')));
        self::assertInstanceOf(\DateTimeImmutable::class, $sun['sunrise']);
        // Around 06:15 local time at the summer solstice; about 15 h of daylight.
        self::assertSame('06', $sun['sunrise']->setTimezone(new \DateTimeZone('Europe/Madrid'))->format('H'));
        self::assertNull($sun['polar']);
        self::assertGreaterThan(14 * 3600, $sun['day_length_seconds']);

        $elevation = $astro->solarElevation(new \DateTimeImmutable('2026-06-21T11:50:00Z'));
        self::assertGreaterThan(65.0, $elevation);
        self::assertLessThan(75.0, $elevation);
    }
}
