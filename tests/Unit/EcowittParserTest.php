<?php

declare(strict_types=1);

namespace Meteo\Tests\Unit;

use Meteo\Weather\Ecowitt\EcowittClient;
use Meteo\Weather\Ecowitt\EcowittException;
use Meteo\Weather\Ecowitt\EcowittParser;
use PHPUnit\Framework\TestCase;

final class EcowittParserTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function fixture(string $name): array
    {
        $decoded = json_decode((string) file_get_contents(__DIR__ . '/../Fixtures/' . $name), true, 64, JSON_THROW_ON_ERROR);

        return EcowittClient::validateEnvelope($decoded);
    }

    public function testRealTimeCoreValues(): void
    {
        $envelope = self::fixture('real_time.json');
        $obs = (new EcowittParser())->parseRealTime($envelope['data'], (int) $envelope['time']);
        $m = $obs->measurement;

        self::assertSame(1778499955, $m->measuredAt->getTimestamp(), 'uses the sensor time, not the envelope time');
        self::assertSame(21.4, $m->get('outdoor_temperature'));
        self::assertSame(58.0, (float) $m->get('outdoor_humidity'));
        self::assertSame(1016.4, $m->get('pressure_relative'));
        self::assertSame(11.2, $m->get('wind_speed'));
        self::assertSame(135.0, (float) $m->get('wind_direction'));
        self::assertSame(245.8, $m->get('rainfall_yearly'));
        self::assertSame(612.3, $m->get('solar_radiation'));
        self::assertSame(5.0, (float) $m->get('uv_index'));
    }

    public function testDashIsNullNotZero(): void
    {
        $envelope = self::fixture('real_time.json');
        $m = (new EcowittParser())->parseRealTime($envelope['data'])->measurement;

        self::assertFalse($m->has('indoor_humidity'));
        self::assertNull($m->get('indoor_humidity'));
        self::assertNull($m->get('co2'), 'absent sensor stays NULL');
    }

    public function testExtraSensorsBecomeReadings(): void
    {
        $envelope = self::fixture('real_time.json');
        $obs = (new EcowittParser())->parseRealTime($envelope['data']);

        $keys = array_map(static fn ($r): string => $r->sensorKey . ':' . $r->metric, $obs->sensorReadings);
        self::assertContains('temp_and_humidity_ch1:temperature', $keys);
        self::assertContains('temp_and_humidity_ch1:humidity', $keys);
        self::assertContains('battery.temp_humidity_sensor_ch1:battery', $keys);
        foreach ($obs->sensorReadings as $reading) {
            self::assertNotSame('camera', $reading->sensorKey, 'camera group is ignored');
            self::assertNotSame('outdoor', $reading->sensorKey, 'core fields are not duplicated');
        }
        $channel = array_values(array_filter($obs->sensorReadings, static fn ($r): bool => $r->sensorKey === 'temp_and_humidity_ch1'))[0];
        self::assertSame(1, $channel->channel);
        self::assertSame('temperature_humidity', $channel->sensorType);
    }

    public function testMissingTimestampFallsBackToEnvelopeThenFails(): void
    {
        $parser = new EcowittParser();
        $data = ['wind' => ['wind_speed' => ['unit' => 'km/h', 'value' => '3']]];
        self::assertSame(1778500000, $parser->parseRealTime($data, 1778500000)->measurement->measuredAt->getTimestamp());

        $this->expectException(EcowittException::class);
        $parser->parseRealTime($data, null);
    }

    public function testHistoryConvertsUnitsAndKeepsNulls(): void
    {
        $envelope = self::fixture('history.json');
        $observations = (new EcowittParser())->parseHistory($envelope['data'], '5min');

        self::assertSame([1778490000, 1778490300, 1778490600], array_keys($observations));

        $first = $observations[1778490000]->measurement;
        self::assertSame('history', $first->source);
        self::assertSame(300, $first->resolutionSeconds);
        self::assertSame(20.0, $first->get('outdoor_temperature'));
        self::assertEqualsWithDelta(16.09, $first->get('wind_speed'), 0.01);
        self::assertEqualsWithDelta(2.54, $first->get('rainfall_daily'), 0.001, 'piezo gauge used when the tipping gauge is absent');
        self::assertEqualsWithDelta(1013.2, $first->get('pressure_relative'), 0.1);

        $second = $observations[1778490300]->measurement;
        self::assertSame(0.0, $second->get('wind_speed'), 'a real zero stays zero');

        $third = $observations[1778490600]->measurement;
        self::assertNull($third->get('outdoor_temperature'));
        self::assertNull($third->get('wind_direction'));
        self::assertSame(58.0, (float) $third->get('outdoor_humidity'));
    }

    public function testEmptyHistoryIsAnEmptyList(): void
    {
        $envelope = EcowittClient::validateEnvelope(['code' => 0, 'msg' => 'success', 'data' => []]);
        self::assertSame([], (new EcowittParser())->parseHistory($envelope['data'], '5min'));
    }

    public function testEnvelopeErrors(): void
    {
        try {
            EcowittClient::validateEnvelope(['code' => 40011, 'msg' => 'Illegal Api_Key parameter']);
            self::fail('expected an exception');
        } catch (EcowittException $e) {
            self::assertSame(40011, $e->apiCode);
            self::assertFalse($e->retryable);
        }

        try {
            EcowittClient::validateEnvelope(['code' => -1, 'msg' => 'System is busy']);
            self::fail('expected an exception');
        } catch (EcowittException $e) {
            self::assertTrue($e->retryable);
        }

        $this->expectException(EcowittException::class);
        EcowittClient::validateEnvelope(['unexpected' => true]);
    }
}
