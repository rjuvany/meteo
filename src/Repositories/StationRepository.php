<?php

declare(strict_types=1);

namespace Meteo\Repositories;

use Meteo\Database\Database;
use Meteo\Support\Config;

final class StationRepository
{
    public const string MAIN_CODE = 'main';
    public const string DEMO_CODE = 'demo';

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function findByCode(string $code): ?array
    {
        return $this->db->fetchOne('SELECT * FROM weather_stations WHERE code = :code', ['code' => $code]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM weather_stations WHERE id = :id', ['id' => $id]);
    }

    /**
     * Creates or updates the configured station (main or demo) from config.
     *
     * @return array<string, mixed>
     */
    public function ensure(Config $config, bool $demo): array
    {
        $code = $demo ? self::DEMO_CODE : self::MAIN_CODE;
        $name = $config->string('station.name') . ($demo ? ' (demo)' : '');

        $row = $this->db->fetchOne(
            'INSERT INTO weather_stations
                (code, name, location, latitude, longitude, altitude_m, timezone, provider, device_mac, device_imei, is_demo)
             VALUES (:code, :name, :location, :lat, :lon, :alt, :tz, :provider, :mac, :imei, :demo)
             ON CONFLICT (code) DO UPDATE SET
                name = EXCLUDED.name,
                location = EXCLUDED.location,
                latitude = EXCLUDED.latitude,
                longitude = EXCLUDED.longitude,
                altitude_m = EXCLUDED.altitude_m,
                timezone = EXCLUDED.timezone,
                device_mac = EXCLUDED.device_mac,
                device_imei = EXCLUDED.device_imei,
                updated_at = now()
             RETURNING *',
            [
                'code' => $code,
                'name' => $name,
                'location' => $config->string('station.location'),
                'lat' => (string) $config->float('station.latitude'),
                'lon' => (string) $config->float('station.longitude'),
                'alt' => (string) $config->float('station.altitude'),
                'tz' => $config->string('app.timezone'),
                'provider' => $demo ? 'demo' : 'ecowitt',
                'mac' => $demo ? null : ($config->string('ecowitt.mac') ?: null),
                'imei' => $demo ? null : ($config->string('ecowitt.device_id') ?: null),
                'demo' => $demo,
            ],
        );

        if ($row === null) {
            throw new \RuntimeException('Could not create the weather station row.');
        }

        return $row;
    }

    /** @param array<string, mixed> $metadata */
    public function updateMetadata(int $id, array $metadata, ?string $model = null): void
    {
        $this->db->run(
            'UPDATE weather_stations
                SET metadata = metadata || CAST(:meta AS jsonb),
                    model = COALESCE(:model, model),
                    updated_at = now()
              WHERE id = :id',
            ['meta' => json_encode($metadata, JSON_THROW_ON_ERROR), 'model' => $model, 'id' => $id],
        );
    }
}
