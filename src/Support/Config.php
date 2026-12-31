<?php

declare(strict_types=1);

namespace Meteo\Support;

use Dotenv\Dotenv;

/**
 * Immutable, validated application configuration.
 *
 * Values come from the process environment, optionally populated from a
 * .env file. Validation runs once at startup so misconfiguration fails fast.
 */
final class Config
{
    /** @param array<string, mixed> $values */
    private function __construct(private readonly array $values)
    {
    }

    public static function load(string $basePath, bool $loadDotenv = true): self
    {
        if ($loadDotenv && is_file($basePath . '/.env')) {
            Dotenv::createImmutable($basePath)->safeLoad();
        }

        return self::fromArray(self::environment(), $basePath);
    }

    /**
     * @param array<string, string> $env
     */
    public static function fromArray(array $env, string $basePath): self
    {
        $get = static fn (string $key, string $default = ''): string
            => trim((string) ($env[$key] ?? $default));

        $errors = [];

        $timezone = $get('APP_TIMEZONE', 'Europe/Madrid');
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            $errors[] = 'APP_TIMEZONE must be a valid IANA time zone identifier.';
        }

        $latitude = self::floatOrNull($get('STATION_LATITUDE'));
        $longitude = self::floatOrNull($get('STATION_LONGITUDE'));
        if ($latitude === null || $latitude < -90 || $latitude > 90) {
            $errors[] = 'STATION_LATITUDE must be a number between -90 and 90.';
        }
        if ($longitude === null || $longitude < -180 || $longitude > 180) {
            $errors[] = 'STATION_LONGITUDE must be a number between -180 and 180.';
        }
        $altitude = self::floatOrNull($get('STATION_ALTITUDE', '0')) ?? 0.0;

        foreach (['DB_HOST', 'DB_DATABASE', 'DB_USERNAME'] as $required) {
            if ($get($required) === '') {
                $errors[] = sprintf('%s is required.', $required);
            }
        }

        $port = self::intInRange($get('DB_PORT', '5432'), 1, 65535, 'DB_PORT', $errors);
        $syncInterval = self::intInRange($get('WEATHER_SYNC_INTERVAL', '300'), 60, 86400, 'WEATHER_SYNC_INTERVAL', $errors);
        $refresh = self::intInRange($get('DASHBOARD_REFRESH_INTERVAL', '60'), 15, 3600, 'DASHBOARD_REFRESH_INTERVAL', $errors);
        $stale = self::intInRange($get('WEATHER_STALE_THRESHOLD', '900'), 60, 604800, 'WEATHER_STALE_THRESHOLD', $errors);
        $cacheTtl = self::intInRange($get('CACHE_TTL', '60'), 0, 86400, 'CACHE_TTL', $errors);
        $retention = self::intInRange($get('RAW_PAYLOAD_RETENTION_DAYS', '90'), 0, 36500, 'RAW_PAYLOAD_RETENTION_DAYS', $errors);
        $rateLimit = self::intInRange($get('API_RATE_LIMIT', '120'), 1, 100000, 'API_RATE_LIMIT', $errors);
        $exportRate = self::intInRange($get('EXPORT_RATE_LIMIT', '10'), 1, 10000, 'EXPORT_RATE_LIMIT', $errors);
        $exportMax = self::intInRange($get('EXPORT_MAX_ROWS', '500000'), 1000, 10000000, 'EXPORT_MAX_ROWS', $errors);
        $connectTimeout = self::intInRange($get('ECOWITT_CONNECT_TIMEOUT', '5'), 1, 60, 'ECOWITT_CONNECT_TIMEOUT', $errors);
        $timeout = self::intInRange($get('ECOWITT_TIMEOUT', '15'), 1, 120, 'ECOWITT_TIMEOUT', $errors);
        $retries = self::intInRange($get('ECOWITT_MAX_RETRIES', '4'), 1, 10, 'ECOWITT_MAX_RETRIES', $errors);

        $calm = self::floatOrNull($get('WIND_CALM_THRESHOLD', '1.0'));
        if ($calm === null || $calm < 0 || $calm > 20) {
            $errors[] = 'WIND_CALM_THRESHOLD must be a number between 0 and 20 (km/h).';
        }

        $logLevel = strtolower($get('LOG_LEVEL', 'warning'));
        $levels = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];
        if (!in_array($logLevel, $levels, true)) {
            $errors[] = 'LOG_LEVEL must be one of: ' . implode(', ', $levels) . '.';
        }

        $cacheDriver = strtolower($get('CACHE_DRIVER', 'file'));
        if (!in_array($cacheDriver, ['file', 'none'], true)) {
            $errors[] = 'CACHE_DRIVER must be "file" or "none".';
        }

        $baseUrl = rtrim($get('ECOWITT_BASE_URL', 'https://api.ecowitt.net/api/v3'), '/');
        if ($baseUrl !== '' && !preg_match('#^https://#i', $baseUrl)) {
            $errors[] = 'ECOWITT_BASE_URL must use https://.';
        }

        $forecastUrl = rtrim($get('OPEN_METEO_BASE_URL', 'https://api.open-meteo.com/v1'), '/');
        if (!preg_match('#^https://#i', $forecastUrl)) {
            $errors[] = 'OPEN_METEO_BASE_URL must use https://.';
        }

        $mac = strtoupper($get('ECOWITT_MAC'));
        if ($mac !== '' && !preg_match('/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac)) {
            $errors[] = 'ECOWITT_MAC must look like AA:BB:CC:DD:EE:FF.';
        }

        if ($errors !== []) {
            throw new ConfigException($errors);
        }

        return new self([
            'base_path' => $basePath,
            'app.name' => $get('APP_NAME', 'Estació Meteo'),
            'app.env' => $get('APP_ENV', 'production'),
            'app.debug' => self::toBool($get('APP_DEBUG', 'false')),
            'app.url' => rtrim($get('APP_URL', ''), '/'),
            'app.timezone' => $timezone,
            'app.locale' => $get('APP_LOCALE', 'ca_ES'),
            'app.demo' => self::toBool($get('DEMO_MODE', 'false')),
            'station.name' => $get('STATION_NAME', 'Estació Meteorològica'),
            'station.location' => $get('STATION_LOCATION', ''),
            'station.latitude' => $latitude,
            'station.longitude' => $longitude,
            'station.altitude' => $altitude,
            'db.host' => $get('DB_HOST'),
            'db.port' => $port,
            'db.database' => $get('DB_DATABASE'),
            'db.username' => $get('DB_USERNAME'),
            'db.password' => (string) ($env['DB_PASSWORD'] ?? ''),
            'db.sslmode' => $get('DB_SSLMODE', 'prefer'),
            'db.migration_username' => $get('DB_MIGRATION_USERNAME') ?: $get('DB_USERNAME'),
            'db.migration_password' => $get('DB_MIGRATION_USERNAME') !== ''
                ? (string) ($env['DB_MIGRATION_PASSWORD'] ?? '')
                : (string) ($env['DB_PASSWORD'] ?? ''),
            'ecowitt.api_key' => $get('ECOWITT_API_KEY'),
            'ecowitt.application_key' => $get('ECOWITT_APPLICATION_KEY'),
            'ecowitt.mac' => $mac,
            'ecowitt.device_id' => $get('ECOWITT_DEVICE_ID'),
            'ecowitt.base_url' => $baseUrl,
            'ecowitt.connect_timeout' => $connectTimeout,
            'ecowitt.timeout' => $timeout,
            'ecowitt.max_retries' => $retries,
            'forecast.enabled' => self::toBool($get('FORECAST_ENABLED', 'true')),
            'forecast.base_url' => $forecastUrl,
            'weather.sync_interval' => $syncInterval,
            'weather.refresh_interval' => $refresh,
            'weather.stale_threshold' => $stale,
            'weather.raw_retention_days' => $retention,
            'weather.calm_threshold' => $calm,
            'cache.driver' => $cacheDriver,
            'cache.ttl' => $cacheTtl,
            'cache.path' => $basePath . '/storage/cache',
            'api.rate_limit' => $rateLimit,
            'api.export_rate_limit' => $exportRate,
            'api.export_max_rows' => $exportMax,
            'http.trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', $get('TRUSTED_PROXIES'))))),
            'log.level' => $logLevel,
            'log.path' => $basePath . '/storage/logs',
        ]);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
    }

    public function string(string $key): string
    {
        return (string) ($this->values[$key] ?? '');
    }

    public function int(string $key): int
    {
        return (int) ($this->values[$key] ?? 0);
    }

    public function float(string $key): float
    {
        return (float) ($this->values[$key] ?? 0.0);
    }

    public function bool(string $key): bool
    {
        return (bool) ($this->values[$key] ?? false);
    }

    public function isDemo(): bool
    {
        return $this->bool('app.demo');
    }

    /** Demo mode never shows a real forecast next to synthetic measurements. */
    public function forecastEnabled(): bool
    {
        return $this->bool('forecast.enabled') && !$this->isDemo();
    }

    public function isDebug(): bool
    {
        return $this->bool('app.debug') && $this->string('app.env') !== 'production';
    }

    public function timezone(): \DateTimeZone
    {
        return new \DateTimeZone($this->string('app.timezone'));
    }

    /**
     * Ecowitt credentials are only required for commands that call the API.
     *
     * @return list<string> Missing setting names (empty when complete).
     */
    public function missingEcowittSettings(): array
    {
        $missing = [];
        foreach (['ecowitt.api_key' => 'ECOWITT_API_KEY', 'ecowitt.application_key' => 'ECOWITT_APPLICATION_KEY'] as $key => $name) {
            if ($this->string($key) === '') {
                $missing[] = $name;
            }
        }
        if ($this->string('ecowitt.mac') === '' && $this->string('ecowitt.device_id') === '') {
            $missing[] = 'ECOWITT_MAC or ECOWITT_DEVICE_ID';
        }
        if ($this->string('ecowitt.base_url') === '') {
            $missing[] = 'ECOWITT_BASE_URL';
        }

        return $missing;
    }

    /**
     * Values that must never appear in logs or output.
     *
     * @return list<string>
     */
    public function secrets(): array
    {
        return array_values(array_filter([
            $this->string('ecowitt.api_key'),
            $this->string('ecowitt.application_key'),
            $this->string('db.password'),
            $this->string('db.migration_password'),
        ], static fn (string $v): bool => strlen($v) >= 4));
    }

    /** @return array<string, string> */
    private static function environment(): array
    {
        $env = [];
        foreach (array_merge(getenv() ?: [], $_ENV, $_SERVER) as $key => $value) {
            if (is_string($key) && is_scalar($value)) {
                $env[$key] = (string) $value;
            }
        }

        return $env;
    }

    private static function floatOrNull(string $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private static function toBool(string $value): bool
    {
        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    /** @param list<string> $errors */
    private static function intInRange(string $value, int $min, int $max, string $name, array &$errors): int
    {
        if (!preg_match('/^-?\d+$/', $value) || (int) $value < $min || (int) $value > $max) {
            $errors[] = sprintf('%s must be an integer between %d and %d.', $name, $min, $max);

            return $min;
        }

        return (int) $value;
    }
}
