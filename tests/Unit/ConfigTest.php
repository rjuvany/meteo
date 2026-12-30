<?php

declare(strict_types=1);

namespace Meteo\Tests\Unit;

use Meteo\Support\Config;
use Meteo\Support\ConfigException;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    /** @return array<string, string> */
    public static function validEnv(): array
    {
        return [
            'APP_TIMEZONE' => 'Europe/Madrid',
            'STATION_LATITUDE' => '41.6136',
            'STATION_LONGITUDE' => '2.6564',
            'STATION_ALTITUDE' => '10',
            'DB_HOST' => 'localhost',
            'DB_DATABASE' => 'weather',
            'DB_USERNAME' => 'weather_app',
            'DB_PASSWORD' => 'runtime-secret',
        ];
    }

    public function testDefaults(): void
    {
        $config = Config::fromArray(self::validEnv(), '/srv/meteo');

        self::assertSame(5432, $config->int('db.port'));
        self::assertSame(300, $config->int('weather.sync_interval'));
        self::assertSame('https://api.ecowitt.net/api/v3', $config->string('ecowitt.base_url'));
        self::assertFalse($config->isDemo());
        self::assertSame('Europe/Madrid', $config->timezone()->getName());
        self::assertSame('weather_app', $config->string('db.migration_username'), 'falls back to the runtime user');
        self::assertSame('/srv/meteo/storage/cache', $config->string('cache.path'));
    }

    public function testMissingEcowittSettings(): void
    {
        $config = Config::fromArray(self::validEnv(), '/srv/meteo');
        $missing = $config->missingEcowittSettings();
        self::assertContains('ECOWITT_API_KEY', $missing);
        self::assertContains('ECOWITT_APPLICATION_KEY', $missing);

        $config = Config::fromArray(self::validEnv() + [
            'ECOWITT_API_KEY' => 'k', 'ECOWITT_APPLICATION_KEY' => 'a', 'ECOWITT_MAC' => 'AA:BB:CC:DD:EE:FF',
        ], '/srv/meteo');
        self::assertSame([], $config->missingEcowittSettings());
    }

    public function testInvalidValuesAreReportedTogether(): void
    {
        try {
            Config::fromArray([
                'APP_TIMEZONE' => 'Mars/Olympus',
                'STATION_LATITUDE' => '123',
                'STATION_LONGITUDE' => 'east',
                'DB_HOST' => '',
                'DB_DATABASE' => 'weather',
                'DB_USERNAME' => 'weather_app',
                'ECOWITT_MAC' => 'not-a-mac',
                'ECOWITT_BASE_URL' => 'http://insecure.example',
                'WEATHER_SYNC_INTERVAL' => '5',
            ], '/srv/meteo');
            self::fail('expected ConfigException');
        } catch (ConfigException $e) {
            $message = $e->getMessage();
            foreach (['APP_TIMEZONE', 'STATION_LATITUDE', 'STATION_LONGITUDE', 'DB_HOST', 'ECOWITT_MAC', 'ECOWITT_BASE_URL', 'WEATHER_SYNC_INTERVAL'] as $key) {
                self::assertStringContainsString($key, $message);
            }
        }
    }

    public function testSecretsListForRedaction(): void
    {
        $config = Config::fromArray(self::validEnv() + ['ECOWITT_API_KEY' => 'abcdef123456'], '/srv/meteo');
        self::assertContains('abcdef123456', $config->secrets());
        self::assertContains('runtime-secret', $config->secrets());
    }

    public function testTrustedProxiesList(): void
    {
        $config = Config::fromArray(self::validEnv() + ['TRUSTED_PROXIES' => ' 10.0.0.1, 172.16.0.0/12 ,'], '/srv/meteo');
        self::assertSame(['10.0.0.1', '172.16.0.0/12'], $config->get('http.trusted_proxies'));
    }
}
