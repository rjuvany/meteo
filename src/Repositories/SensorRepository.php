<?php

declare(strict_types=1);

namespace Meteo\Repositories;

use Meteo\Database\Database;
use Meteo\Models\SensorReading;

final class SensorRepository
{
    /** @var array<string, int> sensor_key => id cache per station */
    private array $ids = [];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Registers sensors (discovery) and stores their readings idempotently.
     *
     * @param list<SensorReading> $readings
     * @return int readings inserted
     */
    public function saveReadings(int $stationId, array $readings): int
    {
        $inserted = 0;
        foreach ($readings as $reading) {
            $sensorId = $this->sensorId($stationId, $reading);
            $row = $this->db->fetchOne(
                'INSERT INTO weather_sensor_readings (sensor_id, measured_at, metric, value, unit)
                 VALUES (:sid, CAST(:at AS timestamptz), :metric, CAST(:value AS real), :unit)
                 ON CONFLICT (sensor_id, metric, measured_at) DO UPDATE SET value = EXCLUDED.value, unit = EXCLUDED.unit
                 RETURNING (xmax = 0) AS inserted',
                [
                    'sid' => $sensorId,
                    'at' => MeasurementRepository::ts($reading->measuredAt),
                    'metric' => $reading->metric,
                    'value' => $reading->value === null ? null : (string) $reading->value,
                    'unit' => $reading->unit,
                ],
            );
            if ($row !== null && filter_var($row['inserted'], FILTER_VALIDATE_BOOLEAN)) {
                $inserted++;
            }
        }

        return $inserted;
    }

    /**
     * Sensors with their latest reading per metric.
     *
     * @return list<array<string, mixed>>
     */
    public function listWithLatest(int $stationId, ?\DateTimeImmutable $activeSince = null): array
    {
        return $this->db->fetchAll(
            'SELECT s.sensor_key, s.sensor_type, s.channel, s.name, s.first_seen_at, s.last_seen_at,
                    r.metric, r.value, r.unit, r.measured_at
               FROM weather_sensors s
               JOIN LATERAL (
                    SELECT DISTINCT ON (metric) metric, value, unit, measured_at
                      FROM weather_sensor_readings
                     WHERE sensor_id = s.id
                       AND measured_at > s.last_seen_at - interval \'1 hour\'
                     ORDER BY metric, measured_at DESC
               ) r ON true
              WHERE s.station_id = :s AND s.is_active
                AND s.last_seen_at >= CAST(:since AS timestamptz)
              ORDER BY s.sensor_type, s.channel NULLS FIRST, s.sensor_key, r.metric',
            [
                's' => $stationId,
                'since' => MeasurementRepository::ts($activeSince ?? new \DateTimeImmutable('-7 days')),
            ],
        );
    }

    private function sensorId(int $stationId, SensorReading $reading): int
    {
        $cacheKey = $stationId . '|' . $reading->sensorKey;
        $at = MeasurementRepository::ts($reading->measuredAt);

        if (isset($this->ids[$cacheKey])) {
            $this->db->run(
                'UPDATE weather_sensors SET last_seen_at = GREATEST(last_seen_at, CAST(:at AS timestamptz)), is_active = true WHERE id = :id',
                ['at' => $at, 'id' => $this->ids[$cacheKey]],
            );

            return $this->ids[$cacheKey];
        }

        $id = (int) $this->db->fetchValue(
            'INSERT INTO weather_sensors (station_id, sensor_key, sensor_type, channel, first_seen_at, last_seen_at)
             VALUES (:s, :key, :type, :channel, CAST(:at AS timestamptz), CAST(:at2 AS timestamptz))
             ON CONFLICT (station_id, sensor_key) DO UPDATE SET
                last_seen_at = GREATEST(weather_sensors.last_seen_at, EXCLUDED.last_seen_at),
                first_seen_at = LEAST(weather_sensors.first_seen_at, EXCLUDED.first_seen_at),
                is_active = true
             RETURNING id',
            [
                's' => $stationId,
                'key' => $reading->sensorKey,
                'type' => $reading->sensorType,
                'channel' => $reading->channel,
                'at' => $at,
                'at2' => $at,
            ],
        );

        return $this->ids[$cacheKey] = $id;
    }
}
