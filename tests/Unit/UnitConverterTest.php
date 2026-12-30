<?php

declare(strict_types=1);

namespace Meteo\Tests\Unit;

use Meteo\Weather\UnitConverter;
use PHPUnit\Framework\TestCase;

final class UnitConverterTest extends TestCase
{
    public function testTemperature(): void
    {
        self::assertSame(21.5, UnitConverter::temperature(21.5, '℃'));
        self::assertSame(21.5, UnitConverter::temperature(21.5, '°C'));
        self::assertEqualsWithDelta(0.0, UnitConverter::temperature(32.0, '℉'), 1e-9);
        self::assertEqualsWithDelta(100.0, UnitConverter::temperature(212.0, 'F'), 1e-9);
        self::assertNull(UnitConverter::temperature(10.0, 'parsecs'));
    }

    public function testPressure(): void
    {
        self::assertSame(1013.2, UnitConverter::pressure(1013.2, 'hPa'));
        self::assertEqualsWithDelta(1013.25, UnitConverter::pressure(29.92, 'inHg'), 0.1);
        self::assertEqualsWithDelta(1013.25, UnitConverter::pressure(760.0, 'mmHg'), 0.1);
    }

    public function testSpeed(): void
    {
        self::assertSame(10.0, UnitConverter::speed(10.0, 'km/h'));
        self::assertEqualsWithDelta(36.0, UnitConverter::speed(10.0, 'm/s'), 1e-9);
        self::assertEqualsWithDelta(16.09, UnitConverter::speed(10.0, 'mph'), 0.01);
        self::assertEqualsWithDelta(18.52, UnitConverter::speed(10.0, 'knots'), 0.01);
    }

    public function testRainfall(): void
    {
        self::assertSame(2.4, UnitConverter::rainfall(2.4, 'mm'));
        self::assertEqualsWithDelta(25.4, UnitConverter::rainfall(1.0, 'in'), 1e-9);
        self::assertEqualsWithDelta(25.4, UnitConverter::rainRate(1.0, 'in/hr'), 1e-9);
        self::assertSame(3.0, UnitConverter::rainRate(3.0, 'mm/hr'));
    }

    public function testSolarFromLuxIsEstimated(): void
    {
        [$value, $estimated] = UnitConverter::solar(500.0, 'W/m²');
        self::assertSame(500.0, $value);
        self::assertFalse($estimated);

        [$value, $estimated] = UnitConverter::solar(126700.0, 'lux');
        self::assertEqualsWithDelta(1000.0, $value, 0.01);
        self::assertTrue($estimated);
    }

    public function testPassthroughRequiresExpectedUnit(): void
    {
        self::assertSame(55.0, UnitConverter::passthrough(55.0, '%', '%'));
        self::assertSame(12.0, UnitConverter::passthrough(12.0, 'µg/m3', 'µg/m³'));
        self::assertNull(UnitConverter::passthrough(55.0, 'ppb', 'ppm'));
    }
}
