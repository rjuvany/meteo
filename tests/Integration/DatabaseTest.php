<?php

declare(strict_types=1);

namespace Meteo\Tests\Integration;

use Meteo\Database\Database;
use Meteo\Database\Migrator;
use Meteo\Models\Measurement;
use Meteo\Repositories\ForecastRepository;
use Meteo\Repositories\HistoryRepository;
use Meteo\Repositories\MeasurementRepository;
use Meteo\Repositories\StationRepository;
use Meteo\Services\AggregationService;
use Meteo\Services\RainfallService;
use Meteo\Support\Config;
use Meteo\Tests\Unit\ConfigTest;
use Meteo\Weather\RainfallCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real PostgreSQL server given by TEST_DB_DSN, e.g.
 *   TEST_DB_DSN='pgsql:host=127.0.0.1;port=5432;dbname=weather_test;user=u;password=p'
 *
 * Everything happens inside a temporary schema that is dropped afterwards;
 * existing tables are never touched. The user needs CREATE on the database.
 */
final class DatabaseTest extends TestCase
{
    private static ?\PDO $pdo = null;
    private static string $schema = '';
    private static Database $db;
    private static int $stationId;

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('TEST_DB_DSN');
        if ($dsn === false || $dsn === '') {
            return;
        }
        self::$pdo = new \PDO($dsn, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
        self::$schema = 'meteo_test_' . bin2hex(random_bytes(4));
        self::$pdo->exec('CREATE SCHEMA ' . self::$schema);
        self::$pdo->exec('SET search_path TO ' . self::$schema);
        self::$pdo->exec("SET TIME ZONE 'UTC'");
        self::$db = Database::fromPdo(self::$pdo);

        (new Migrator(self::$db, dirname(__DIR__, 2) . '/database/migrations'))->migrate();
        $config = Config::fromArray(ConfigTest::validEnv(), sys_get_temp_dir());
        self::$stationId = (int) (new StationRepository(self::$db))->ensure($config, false)['id'];
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$pdo !== null && self::$schema !== '') {
            self::$pdo->exec('DROP SCHEMA ' . self::$schema . ' CASCADE');
        }
    }

    protected function setUp(): void
    {
        if (self::$pdo === null) {
            self::markTestSkipped('Set TEST_DB_DSN to run database integration tests.');
        }
    }

    private static function measurement(string $utc, array $values): Measurement
    {
        $m = new Measurement(new \DateTimeImmutable($utc));
        foreach ($values as $column => $value) {
            $m->set($column, $value);
        }

        return $m;
    }

    public function testInsertIsIdempotentAndSkipsNearDuplicates(): void
    {
        $repo = new MeasurementRepository(self::$db);
        $before = $repo->count(self::$stationId);

        self::assertTrue($repo->save(self::$stationId, self::measurement('2026-01-10T10:00:00Z', ['outdoor_temperature' => 12.5])));
        $repo->save(self::$stationId, self::measurement('2026-01-10T10:00:00Z', ['outdoor_temperature' => 12.5]));
        $repo->save(self::$stationId, self::measurement('2026-01-10T10:01:00Z', ['outdoor_temperature' => 12.6]));

        self::assertSame($before + 1, $repo->count(self::$stationId));
    }

    public function testNullIsStoredAsNull(): void
    {
        $repo = new MeasurementRepository(self::$db);
        $repo->save(self::$stationId, self::measurement('2026-01-11T10:00:00Z', ['outdoor_temperature' => 0.0, 'outdoor_humidity' => null]));
        $row = self::$db->fetchOne(
            'SELECT outdoor_temperature, outdoor_humidity FROM weather_measurements WHERE station_id = :s AND measured_at = :t',
            ['s' => self::$stationId, 't' => '2026-01-11T10:00:00Z'],
        );
        self::assertNotNull($row);
        self::assertSame(0.0, (float) $row['outdoor_temperature']);
        self::assertNull($row['outdoor_humidity']);
    }

    public function testRainIncrementsAndLocalDailySummary(): void
    {
        $tz = new \DateTimeZone('Europe/Madrid');
        $repo = new MeasurementRepository(self::$db);
        // 2026-10-25 is the 25-hour DST day in Madrid. Daily counter resets at local midnight.
        $series = [
            ['2026-10-24T21:50:00Z', 4.0, 14.0],   // 23:50 local on the 24th
            ['2026-10-24T22:05:00Z', 0.5, 15.0],   // 00:05 local on the 25th (reset)
            ['2026-10-25T10:00:00Z', 2.5, 20.0],
            ['2026-10-25T22:55:00Z', 3.0, 11.0],   // 23:55 local (CET)
            ['2026-10-25T23:05:00Z', 0.0, 10.0],   // 00:05 local on the 26th (reset)
        ];
        foreach ($series as [$t, $rain, $temp]) {
            $repo->save(self::$stationId, self::measurement($t, ['rainfall_daily' => $rain, 'outdoor_temperature' => $temp]));
        }

        $rain = new RainfallService($repo, new RainfallCalculator($tz));
        $rain->recompute(self::$stationId, new \DateTimeImmutable('2026-10-24T00:00:00Z'), new \DateTimeImmutable('2026-10-27T00:00:00Z'));

        $aggregation = new AggregationService(self::$db, $tz, 300, 1.0);
        $aggregation->rebuildDays(self::$stationId, new \DateTimeImmutable('2026-10-25', $tz), new \DateTimeImmutable('2026-10-25', $tz));

        $day = self::$db->fetchOne(
            'SELECT rainfall_total, temperature_min, temperature_max, measurement_count FROM weather_daily_summary
              WHERE station_id = :s AND local_date = :d',
            ['s' => self::$stationId, 'd' => '2026-10-25'],
        );
        self::assertNotNull($day);
        // 0.5 (since reset) + 2.0 + 0.5 = 3.0 mm, the final counter value of the local day.
        self::assertEqualsWithDelta(3.0, (float) $day['rainfall_total'], 0.001);
        self::assertSame(11.0, (float) $day['temperature_min']);
        self::assertSame(20.0, (float) $day['temperature_max']);
        self::assertSame(3, (int) $day['measurement_count']);

        $history = new HistoryRepository(self::$db, $tz, 1.0);
        self::assertEqualsWithDelta(
            3.0,
            $history->rainSum(self::$stationId, new \DateTimeImmutable('2026-10-25', $tz), new \DateTimeImmutable('2026-10-26', $tz)),
            0.001,
        );
    }

    public function testCircularMeanInSql(): void
    {
        $repo = new MeasurementRepository(self::$db);
        $repo->save(self::$stationId, self::measurement('2026-02-01T10:00:00Z', ['wind_direction' => 350, 'wind_speed' => 10.0]));
        $repo->save(self::$stationId, self::measurement('2026-02-01T10:05:00Z', ['wind_direction' => 10, 'wind_speed' => 10.0]));
        $repo->save(self::$stationId, self::measurement('2026-02-01T10:10:00Z', ['wind_direction' => 180, 'wind_speed' => 0.2]));

        $stats = (new HistoryRepository(self::$db, new \DateTimeZone('Europe/Madrid'), 1.0))->stats(
            self::$stationId,
            'wind_direction',
            new \DateTimeImmutable('2026-02-01T09:59:00Z'),
            new \DateTimeImmutable('2026-02-01T10:11:00Z'),
        );
        self::assertSame(1, (int) $stats['calm']);
        $mean = (float) $stats['mean'];
        self::assertEqualsWithDelta(0.0, min($mean, 360.0 - $mean), 0.5, 'vector mean of 350° and 10° is north, calm excluded');
    }

    public function testForecastIsReplacedAtomically(): void
    {
        $row = static fn (string $date, ?float $rain): array => [
            'forecast_date' => $date, 'weather_code' => 3, 'temperature_min' => -1.5, 'temperature_max' => 14.2,
            'precipitation_sum' => $rain, 'precipitation_probability' => null, 'wind_speed_max' => 15.0,
            'wind_gust_max' => 27.0, 'wind_direction' => 350,
        ];
        $repo = new ForecastRepository(self::$db);
        $repo->replace(self::$stationId, [$row('2026-12-30', 0.0), $row('2026-12-31', 1.0)], new \DateTimeImmutable('2026-12-30T10:00:00Z'));
        $repo->replace(self::$stationId, [$row('2026-12-31', null), $row('2027-01-01', 0.0)], new \DateTimeImmutable('2026-12-31T10:00:00Z'));

        $rows = $repo->from(self::$stationId, '2026-01-01', 10);
        self::assertSame(['2026-12-31', '2027-01-01'], array_column($rows, 'forecast_date'), 'past days are removed');
        self::assertNull($rows[0]['precipitation_sum']);
        self::assertSame(0.0, (float) $rows[1]['precipitation_sum']);
        self::assertSame(-1.5, (float) $rows[0]['temperature_min']);
        self::assertSame('2026-12-31T10:00:00Z', MeasurementRepository::ts($repo->fetchedAt(self::$stationId)));
        self::assertCount(1, $repo->from(self::$stationId, '2027-01-01', 10));
    }
}
