<?php

declare(strict_types=1);

namespace Meteo\Tests\Unit;

use Meteo\Services\ForecastService;
use Meteo\Support\Config;
use Meteo\Support\ConfigException;
use Meteo\Support\Format;
use Meteo\Support\Translator;
use Meteo\Weather\OpenMeteo\OpenMeteoParser;
use PHPUnit\Framework\TestCase;

final class ForecastServiceTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function present(string $now, string $fetchedAt = '2026-12-31 11:00:00+00'): array
    {
        $response = json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/open_meteo_daily.json'), true);
        $rows = array_map(static fn (array $r): array => $r + ['fetched_at' => $fetchedAt], OpenMeteoParser::parse($response));

        return ForecastService::present($rows, new \DateTimeImmutable($now), new \DateTimeZone('Europe/Madrid'));
    }

    public function testShowsThreeDaysFromToday(): void
    {
        $forecast = self::present('2026-12-31T12:00:00Z');

        self::assertTrue($forecast['available']);
        self::assertFalse($forecast['stale']);
        self::assertSame('2026-12-31T12:00:00+01:00', $forecast['fetched_at']);
        self::assertSame(['2026-12-31', '2027-01-01', '2027-01-02'], array_column($forecast['days'], 'date'));
        self::assertSame('overcast', $forecast['days'][0]['condition']);
        self::assertSame(0, $forecast['days'][0]['compass_index']);
        self::assertNull($forecast['days'][2]['precipitation_sum']);
    }

    public function testDayChangesAtLocalMidnight(): void
    {
        // 23:30 UTC on the 31st is already 00:30 on 1 January in Madrid.
        $forecast = self::present('2026-12-31T23:30:00Z', '2026-12-31 23:00:00+00');

        self::assertSame(['2027-01-01', '2027-01-02', '2027-01-03'], array_column($forecast['days'], 'date'));
    }

    public function testStaleAfterSixHoursAndHiddenAfterADay(): void
    {
        self::assertFalse(self::present('2026-12-31T17:00:00Z')['stale']);
        self::assertTrue(self::present('2026-12-31T17:00:01Z')['stale']);
        self::assertTrue(self::present('2027-01-01T11:00:00Z')['available']);

        $expired = self::present('2027-01-01T11:00:01Z');
        self::assertFalse($expired['available']);
        self::assertSame([], $expired['days']);
    }

    public function testConfiguration(): void
    {
        $load = static fn (array $env): Config => Config::fromArray($env + ConfigTest::validEnv(), '/srv/meteo');

        self::assertTrue($load([])->forecastEnabled());
        self::assertFalse($load(['FORECAST_ENABLED' => 'false'])->forecastEnabled());
        self::assertFalse($load(['DEMO_MODE' => 'true'])->forecastEnabled());
        $this->expectException(ConfigException::class);
        $load(['OPEN_METEO_BASE_URL' => 'http://api.open-meteo.com/v1']);
    }

    public function testDayNames(): void
    {
        $fmt = new Format(Translator::fromFile(dirname(__DIR__, 2) . '/resources/lang/ca.php'), new \DateTimeZone('Europe/Madrid'));
        $now = new \DateTimeImmutable('2026-12-31T12:00:00Z');

        self::assertSame('Avui', $fmt->relativeDay('2026-12-31', $now));
        self::assertSame('Demà', $fmt->relativeDay('2027-01-01', $now));
        self::assertSame('Demà passat', $fmt->relativeDay('2027-01-02', $now));
        self::assertSame('dv. 1 gen.', $fmt->shortDay('2027-01-01'));
    }
}
