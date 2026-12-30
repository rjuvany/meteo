<?php

declare(strict_types=1);

namespace Meteo\Repositories;

use Meteo\Database\Database;

/**
 * Read access to weather_daily_summary (local-day statistics).
 */
final class SummaryRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function day(int $stationId, string $localDate): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM weather_daily_summary WHERE station_id = :s AND local_date = CAST(:d AS date)',
            ['s' => $stationId, 'd' => $localDate],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function days(int $stationId, string $fromDate, string $toDate): array
    {
        return $this->db->fetchAll(
            'SELECT local_date, temperature_min, temperature_max, temperature_avg, humidity_avg,
                    pressure_avg, wind_gust_max, wind_speed_avg, rainfall_total, solar_radiation_max,
                    uv_index_max, availability_pct
               FROM weather_daily_summary
              WHERE station_id = :s AND local_date BETWEEN CAST(:f AS date) AND CAST(:t AS date)
              ORDER BY local_date',
            ['s' => $stationId, 'f' => $fromDate, 't' => $toDate],
        );
    }

    /** Rain total over local dates (NULL if no day had rain data). */
    public function rainTotal(int $stationId, string $fromDate, string $toDate): ?float
    {
        $value = $this->db->fetchValue(
            'SELECT sum(rainfall_total) FROM weather_daily_summary
              WHERE station_id = :s AND local_date BETWEEN CAST(:f AS date) AND CAST(:t AS date)',
            ['s' => $stationId, 'f' => $fromDate, 't' => $toDate],
        );

        return $value === null ? null : (float) $value;
    }

    /**
     * Monthly rainfall totals.
     *
     * @return list<array{month: string, total: ?float, days: int}>
     */
    public function monthlyRainfall(int $stationId, string $fromDate, string $toDate): array
    {
        $rows = $this->db->fetchAll(
            "SELECT to_char(date_trunc('month', local_date), 'YYYY-MM') AS month,
                    sum(rainfall_total) AS total,
                    count(*) FILTER (WHERE rainfall_total IS NOT NULL) AS days,
                    count(*) FILTER (WHERE rainfall_total >= 1.0) AS rain_days
               FROM weather_daily_summary
              WHERE station_id = :s AND local_date BETWEEN CAST(:f AS date) AND CAST(:t AS date)
              GROUP BY 1 ORDER BY 1",
            ['s' => $stationId, 'f' => $fromDate, 't' => $toDate],
        );

        return array_map(static fn (array $r): array => [
            'month' => (string) $r['month'],
            'total' => $r['total'] === null ? null : round((float) $r['total'], 1),
            'days' => (int) $r['days'],
            'rain_days' => (int) $r['rain_days'],
        ], $rows);
    }

    /**
     * Monthly mean temperature per year (annual comparison chart).
     *
     * @return list<array{year: int, month: int, avg: ?float, min: ?float, max: ?float}>
     */
    public function monthlyTemperatureByYear(int $stationId, int $years = 5): array
    {
        $rows = $this->db->fetchAll(
            "SELECT extract(year FROM local_date)::int AS year,
                    extract(month FROM local_date)::int AS month,
                    avg(temperature_avg) AS avg,
                    min(temperature_min) AS min,
                    max(temperature_max) AS max
               FROM weather_daily_summary
              WHERE station_id = :s
                AND local_date >= make_date(extract(year FROM current_date)::int - :y, 1, 1)
              GROUP BY 1, 2 ORDER BY 1, 2",
            ['s' => $stationId, 'y' => $years - 1],
        );

        return array_map(static fn (array $r): array => [
            'year' => (int) $r['year'],
            'month' => (int) $r['month'],
            'avg' => $r['avg'] === null ? null : round((float) $r['avg'], 1),
            'min' => $r['min'] === null ? null : round((float) $r['min'], 1),
            'max' => $r['max'] === null ? null : round((float) $r['max'], 1),
        ], $rows);
    }

    /**
     * All-time records with timestamps.
     *
     * @return array<string, array{value: float, at: string}|null>
     */
    public function records(int $stationId): array
    {
        $one = function (string $sql) use ($stationId): ?array {
            $row = $this->db->fetchOne($sql, ['s' => $stationId]);

            return $row === null || $row['value'] === null
                ? null
                : ['value' => round((float) $row['value'], 1), 'at' => (string) $row['at']];
        };

        return [
            'temperature_max' => $one('SELECT temperature_max AS value, temperature_max_at AS at FROM weather_daily_summary
                WHERE station_id = :s AND temperature_max IS NOT NULL ORDER BY temperature_max DESC, local_date LIMIT 1'),
            'temperature_min' => $one('SELECT temperature_min AS value, temperature_min_at AS at FROM weather_daily_summary
                WHERE station_id = :s AND temperature_min IS NOT NULL ORDER BY temperature_min ASC, local_date LIMIT 1'),
            'wind_gust_max' => $one('SELECT wind_gust_max AS value, wind_gust_max_at AS at FROM weather_daily_summary
                WHERE station_id = :s AND wind_gust_max IS NOT NULL ORDER BY wind_gust_max DESC, local_date LIMIT 1'),
            'rainfall_day_max' => $one('SELECT rainfall_total AS value, local_date::text AS at FROM weather_daily_summary
                WHERE station_id = :s AND rainfall_total IS NOT NULL ORDER BY rainfall_total DESC, local_date LIMIT 1'),
            'rainfall_month_max' => $one("SELECT sum(rainfall_total) AS value, to_char(date_trunc('month', local_date), 'YYYY-MM') AS at
                FROM weather_daily_summary WHERE station_id = :s AND rainfall_total IS NOT NULL
                GROUP BY 2 ORDER BY 1 DESC, 2 LIMIT 1"),
            'pressure_max' => $one('SELECT pressure_max AS value, pressure_max_at AS at FROM weather_daily_summary
                WHERE station_id = :s AND pressure_max IS NOT NULL ORDER BY pressure_max DESC, local_date LIMIT 1'),
            'pressure_min' => $one('SELECT pressure_min AS value, pressure_min_at AS at FROM weather_daily_summary
                WHERE station_id = :s AND pressure_min IS NOT NULL ORDER BY pressure_min ASC, local_date LIMIT 1'),
        ];
    }

    /** First and last local dates with a summary. */
    public function bounds(int $stationId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT min(local_date)::text AS first, max(local_date)::text AS last FROM weather_daily_summary WHERE station_id = :s',
            ['s' => $stationId],
        );

        return ($row === null || $row['first'] === null) ? null : $row;
    }
}
