<?php

declare(strict_types=1);

namespace Meteo\Tests\Unit;

use Meteo\Weather\Calculations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CalculationsTest extends TestCase
{
    public function testDewPointMagnus(): void
    {
        self::assertEqualsWithDelta(9.26, Calculations::dewPoint(20.0, 50.0), 0.05);
        self::assertEqualsWithDelta(20.0, Calculations::dewPoint(20.0, 100.0), 0.001);
        self::assertNull(Calculations::dewPoint(20.0, null));
        self::assertNull(Calculations::dewPoint(20.0, 0.0));
        self::assertNull(Calculations::dewPoint(null, 50.0));
    }

    public function testHeatIndexOnlyWithinValidity(): void
    {
        self::assertNull(Calculations::heatIndex(25.0, 80.0), 'below 26.7 °C');
        self::assertNull(Calculations::heatIndex(30.0, 30.0), 'below 40 % RH');
        // NWS table: 90 °F, 70 % → 106 °F (41.1 °C).
        self::assertEqualsWithDelta(41.1, Calculations::heatIndex(32.22, 70.0), 0.5);
        // 86 °F, 50 % → 88 °F (31.1 °C).
        self::assertEqualsWithDelta(31.1, Calculations::heatIndex(30.0, 50.0), 0.5);
    }

    public function testWindChillOnlyWithinValidity(): void
    {
        self::assertEqualsWithDelta(-11.6, Calculations::windChill(-5.0, 20.0), 0.1);
        self::assertNull(Calculations::windChill(12.0, 20.0), 'above 10 °C');
        self::assertNull(Calculations::windChill(5.0, 4.8), 'calm wind');
    }

    public function testFeelsLikeFallsBackToTemperature(): void
    {
        self::assertSame(18.0, Calculations::feelsLike(18.0, 60.0, 10.0));
        self::assertEqualsWithDelta(Calculations::windChill(0.0, 30.0), Calculations::feelsLike(0.0, 80.0, 30.0), 1e-9);
        self::assertNull(Calculations::feelsLike(null, 60.0, 10.0));
    }

    /** @return iterable<string, array{float, int}> */
    public static function beaufortCases(): iterable
    {
        yield 'calm' => [0.5, 0];
        yield 'light air' => [3.0, 1];
        yield 'boundary 6' => [6.0, 2];
        yield 'moderate' => [25.0, 4];
        yield 'fresh' => [30.0, 5];
        yield 'gale' => [70.0, 8];
        yield 'hurricane' => [130.0, 12];
    }

    #[DataProvider('beaufortCases')]
    public function testBeaufort(float $speed, int $force): void
    {
        self::assertSame($force, Calculations::beaufort($speed));
    }

    public function testCompassIndex(): void
    {
        self::assertSame(0, Calculations::compassIndex(0.0));
        self::assertSame(0, Calculations::compassIndex(355.0));
        self::assertSame(1, Calculations::compassIndex(22.5));
        self::assertSame(4, Calculations::compassIndex(90.0));
        self::assertSame(12, Calculations::compassIndex(-90.0));
        self::assertNull(Calculations::compassIndex(null));
    }

    public function testCircularMeanAcrossNorth(): void
    {
        // Arithmetic mean of 350° and 10° would be 180° (wrong); the vector mean is 0°.
        $mean = Calculations::circularMean([350.0, 10.0]);
        self::assertNotNull($mean);
        self::assertEqualsWithDelta(0.0, min($mean, 360.0 - $mean), 1e-6);
        self::assertEqualsWithDelta(45.0, Calculations::circularMean([0.0, 90.0]), 1e-6);
    }

    public function testCircularMeanIgnoresCalmAndOpposites(): void
    {
        self::assertNull(Calculations::circularMean([0.0, 180.0]), 'opposite directions cancel');
        self::assertNull(Calculations::circularMean([]));
        // Calm sample (speed below threshold) is ignored.
        self::assertEqualsWithDelta(90.0, Calculations::circularMean([[90.0, 10.0], [270.0, 0.2]], 1.0), 1e-6);
        // Speed weighting: the stronger wind dominates.
        $weighted = Calculations::circularMean([[0.0, 30.0], [90.0, 10.0]], 0.0, true);
        self::assertEqualsWithDelta(rad2deg(atan2(10.0, 30.0)), $weighted, 1e-6);
    }

    public function testPressureTendency(): void
    {
        self::assertSame(['trend' => 'steady', 'rate' => 'steady'], Calculations::pressureTendency(0.05));
        self::assertSame('falling', Calculations::pressureTendency(-2.0)['trend'] ?? null);
        self::assertSame('normal', Calculations::pressureTendency(-2.0)['rate'] ?? null);
        self::assertSame('rising', Calculations::pressureTendency(7.0)['trend'] ?? null);
        self::assertSame('very_rapidly', Calculations::pressureTendency(7.0)['rate'] ?? null);
        self::assertNull(Calculations::pressureTendency(null));
    }

    public function testScales(): void
    {
        self::assertSame('none', Calculations::rainIntensity(0.0));
        self::assertSame('moderate', Calculations::rainIntensity(10.0));
        self::assertSame('torrential', Calculations::rainIntensity(80.0));
        self::assertSame('low', Calculations::uvRisk(1.4));
        self::assertSame('very_high', Calculations::uvRisk(9.0));
        self::assertSame('extreme', Calculations::uvRisk(11.0));
        self::assertSame('good', Calculations::co2Band(600.0));
        self::assertSame('bad', Calculations::co2Band(2000.0));
        self::assertNull(Calculations::airQualityBand(null, 'pm25'));
    }

    public function testClearSkyRadiation(): void
    {
        self::assertSame(0.0, Calculations::clearSkyRadiation(-5.0));
        $noon = Calculations::clearSkyRadiation(70.0);
        self::assertGreaterThan(900.0, $noon);
        self::assertLessThan(1100.0, $noon);
        self::assertLessThan($noon, Calculations::clearSkyRadiation(20.0));
    }
}
