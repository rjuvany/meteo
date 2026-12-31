<?php

declare(strict_types=1);

namespace Meteo\Repositories;

use Meteo\Database\Database;

final class ForecastRepository
{
    private const array COLUMNS = [
        'weather_code', 'temperature_min', 'temperature_max', 'precipitation_sum', 'precipitation_probability',
        'wind_speed_max', 'wind_gust_max', 'wind_direction',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Atomically replaces the stored forecast with a newer one.
     *
     * @param non-empty-list<array<string, string|int|float|null>> $rows
     */
    public function replace(int $stationId, array $rows, \DateTimeImmutable $fetchedAt): void
    {
        $columns = implode(', ', self::COLUMNS);
        $values = implode(', ', array_map(static fn (string $c): string => ':' . $c, self::COLUMNS));
        $updates = implode(', ', array_map(static fn (string $c): string => "{$c} = EXCLUDED.{$c}", self::COLUMNS));
        $sql = "INSERT INTO weather_forecast_daily (station_id, forecast_date, {$columns}, fetched_at)
                VALUES (:station, :date, {$values}, :fetched)
                ON CONFLICT (station_id, forecast_date) DO UPDATE SET {$updates}, fetched_at = EXCLUDED.fetched_at";
        $fetched = MeasurementRepository::ts($fetchedAt);

        $this->db->transaction(function (Database $db) use ($sql, $stationId, $rows, $fetched): void {
            foreach ($rows as $row) {
                $params = ['station' => $stationId, 'date' => $row['forecast_date'], 'fetched' => $fetched];
                foreach (self::COLUMNS as $column) {
                    $value = $row[$column];
                    $params[$column] = is_float($value) ? (string) $value : $value;
                }
                $db->run($sql, $params);
            }
            // Past days and anything else left over from earlier forecasts.
            $db->run(
                'DELETE FROM weather_forecast_daily WHERE station_id = :station AND fetched_at < :fetched',
                ['station' => $stationId, 'fetched' => $fetched],
            );
        });
    }

    /** @return list<array<string, mixed>> */
    public function from(int $stationId, string $localDate, int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM weather_forecast_daily
              WHERE station_id = :station AND forecast_date >= :date
              ORDER BY forecast_date LIMIT :limit',
            ['station' => $stationId, 'date' => $localDate, 'limit' => $limit],
        );
    }

    public function fetchedAt(int $stationId): ?\DateTimeImmutable
    {
        $value = $this->db->fetchValue(
            'SELECT max(fetched_at) FROM weather_forecast_daily WHERE station_id = :station',
            ['station' => $stationId],
        );

        return $value === null ? null : new \DateTimeImmutable((string) $value);
    }
}
