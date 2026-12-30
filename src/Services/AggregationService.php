<?php

declare(strict_types=1);

namespace Meteo\Services;

use Meteo\Database\Database;
use Meteo\Repositories\MeasurementRepository;

/**
 * Builds weather_daily_summary rows over LOCAL calendar days.
 *
 * - Day boundaries are local midnights converted to UTC, so 23 h and 25 h
 *   days around DST changes are handled by PostgreSQL's time zone rules.
 * - Flagged values (quality_flags has the column) are excluded from the
 *   statistics but remain stored.
 * - Wind direction uses the circular mean with calm observations excluded.
 * - Rainfall is the sum of per-observation increments (never counters).
 *   An increment that spans a data gap is still real rain of that period
 *   (flag "spans_gap" is informative) and is included, as in HistoryRepository.
 */
final class AggregationService
{
    public function __construct(
        private readonly Database $db,
        private readonly \DateTimeZone $timezone,
        private readonly int $syncIntervalSeconds,
        private readonly float $calmThreshold,
    ) {
    }

    /**
     * Rebuilds summaries for local dates in [$from, $to] (inclusive).
     *
     * @return int days written
     */
    public function rebuildDays(int $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $fromDate = $from->setTimezone($this->timezone)->format('Y-m-d');
        $toDate = $to->setTimezone($this->timezone)->format('Y-m-d');
        $start = new \DateTimeImmutable($fromDate . ' 00:00:00', $this->timezone);
        $end = (new \DateTimeImmutable($toDate . ' 00:00:00', $this->timezone))->modify('+1 day');

        $c = static fn (string $col): string => "CASE WHEN quality_flags->>'{$col}' IS NULL THEN {$col} END AS {$col}";

        $sql = "
            WITH src AS (
                SELECT measured_at,
                       (measured_at AT TIME ZONE :tz)::date AS local_date,
                       {$c('outdoor_temperature')},
                       {$c('outdoor_humidity')},
                       {$c('dew_point')},
                       {$c('pressure_relative')},
                       {$c('wind_speed')},
                       {$c('wind_gust')},
                       {$c('wind_direction')},
                       CASE WHEN quality_flags->>'rainfall_increment' IS NULL
                                 OR quality_flags->>'rainfall_increment' = 'spans_gap'
                            THEN rainfall_increment END AS rainfall_increment,
                       {$c('rainfall_rate')},
                       {$c('solar_radiation')},
                       {$c('uv_index')}
                  FROM weather_measurements
                 WHERE station_id = :s
                   AND measured_at >= CAST(:start AS timestamptz)
                   AND measured_at < CAST(:end AS timestamptz)
            ), agg AS (
                SELECT local_date,
                       min(outdoor_temperature) AS temperature_min,
                       (array_agg(measured_at ORDER BY outdoor_temperature ASC, measured_at) FILTER (WHERE outdoor_temperature IS NOT NULL))[1] AS temperature_min_at,
                       max(outdoor_temperature) AS temperature_max,
                       (array_agg(measured_at ORDER BY outdoor_temperature DESC, measured_at) FILTER (WHERE outdoor_temperature IS NOT NULL))[1] AS temperature_max_at,
                       avg(outdoor_temperature) AS temperature_avg,
                       min(outdoor_humidity) AS humidity_min,
                       max(outdoor_humidity) AS humidity_max,
                       avg(outdoor_humidity) AS humidity_avg,
                       avg(dew_point) AS dew_point_avg,
                       min(pressure_relative) AS pressure_min,
                       (array_agg(measured_at ORDER BY pressure_relative ASC, measured_at) FILTER (WHERE pressure_relative IS NOT NULL))[1] AS pressure_min_at,
                       max(pressure_relative) AS pressure_max,
                       (array_agg(measured_at ORDER BY pressure_relative DESC, measured_at) FILTER (WHERE pressure_relative IS NOT NULL))[1] AS pressure_max_at,
                       avg(pressure_relative) AS pressure_avg,
                       avg(wind_speed) AS wind_speed_avg,
                       max(wind_speed) AS wind_speed_max,
                       max(wind_gust) AS wind_gust_max,
                       (array_agg(measured_at ORDER BY wind_gust DESC, measured_at) FILTER (WHERE wind_gust IS NOT NULL))[1] AS wind_gust_max_at,
                       avg(sin(radians(wind_direction))) FILTER (WHERE wind_direction IS NOT NULL AND coalesce(wind_speed, 0) >= :calm) AS dir_sin,
                       avg(cos(radians(wind_direction))) FILTER (WHERE wind_direction IS NOT NULL AND coalesce(wind_speed, 0) >= :calm2) AS dir_cos,
                       sum(rainfall_increment) AS rainfall_total,
                       max(rainfall_rate) AS rainfall_rate_max,
                       max(solar_radiation) AS solar_radiation_max,
                       avg(solar_radiation) AS solar_radiation_avg,
                       max(uv_index) AS uv_index_max,
                       count(*) AS measurement_count
                  FROM src
                 GROUP BY local_date
            )
            INSERT INTO weather_daily_summary (
                station_id, local_date,
                temperature_min, temperature_min_at, temperature_max, temperature_max_at, temperature_avg,
                humidity_min, humidity_max, humidity_avg, dew_point_avg,
                pressure_min, pressure_min_at, pressure_max, pressure_max_at, pressure_avg,
                wind_speed_avg, wind_speed_max, wind_gust_max, wind_gust_max_at, wind_direction_avg,
                rainfall_total, rainfall_rate_max, solar_radiation_max, solar_radiation_avg, uv_index_max,
                measurement_count, expected_count, availability_pct, updated_at
            )
            SELECT :s2, local_date,
                   temperature_min, temperature_min_at, temperature_max, temperature_max_at, temperature_avg,
                   humidity_min, humidity_max, humidity_avg, dew_point_avg,
                   pressure_min, pressure_min_at, pressure_max, pressure_max_at, pressure_avg,
                   wind_speed_avg, wind_speed_max, wind_gust_max, wind_gust_max_at,
                   CASE WHEN abs(dir_sin) < 1e-6 AND abs(dir_cos) < 1e-6 THEN NULL
                        ELSE round(((degrees(atan2(dir_sin, dir_cos)) + 360)::numeric % 360))::smallint END,
                   rainfall_total, rainfall_rate_max, solar_radiation_max, solar_radiation_avg, uv_index_max,
                   measurement_count,
                   exp.expected,
                   least(100, round((measurement_count * 100.0 / nullif(exp.expected, 0))::numeric, 1)),
                   now()
              FROM agg
              CROSS JOIN LATERAL (
                   SELECT (extract(epoch FROM ((local_date + 1)::timestamp AT TIME ZONE :tz2)
                                          - (local_date::timestamp AT TIME ZONE :tz3)) / :interval)::integer AS expected
              ) exp
            ON CONFLICT (station_id, local_date) DO UPDATE SET
                temperature_min = EXCLUDED.temperature_min, temperature_min_at = EXCLUDED.temperature_min_at,
                temperature_max = EXCLUDED.temperature_max, temperature_max_at = EXCLUDED.temperature_max_at,
                temperature_avg = EXCLUDED.temperature_avg,
                humidity_min = EXCLUDED.humidity_min, humidity_max = EXCLUDED.humidity_max, humidity_avg = EXCLUDED.humidity_avg,
                dew_point_avg = EXCLUDED.dew_point_avg,
                pressure_min = EXCLUDED.pressure_min, pressure_min_at = EXCLUDED.pressure_min_at,
                pressure_max = EXCLUDED.pressure_max, pressure_max_at = EXCLUDED.pressure_max_at,
                pressure_avg = EXCLUDED.pressure_avg,
                wind_speed_avg = EXCLUDED.wind_speed_avg, wind_speed_max = EXCLUDED.wind_speed_max,
                wind_gust_max = EXCLUDED.wind_gust_max, wind_gust_max_at = EXCLUDED.wind_gust_max_at,
                wind_direction_avg = EXCLUDED.wind_direction_avg,
                rainfall_total = EXCLUDED.rainfall_total, rainfall_rate_max = EXCLUDED.rainfall_rate_max,
                solar_radiation_max = EXCLUDED.solar_radiation_max, solar_radiation_avg = EXCLUDED.solar_radiation_avg,
                uv_index_max = EXCLUDED.uv_index_max,
                measurement_count = EXCLUDED.measurement_count, expected_count = EXCLUDED.expected_count,
                availability_pct = EXCLUDED.availability_pct, updated_at = now()";

        return $this->db->transaction(function (Database $db) use ($sql, $stationId, $start, $end, $fromDate, $toDate): int {
            $db->run(
                'DELETE FROM weather_daily_summary WHERE station_id = :s AND local_date BETWEEN CAST(:f AS date) AND CAST(:t AS date)',
                ['s' => $stationId, 'f' => $fromDate, 't' => $toDate],
            );

            $tz = $this->timezone->getName();

            return $db->run($sql, [
                'tz' => $tz,
                'tz2' => $tz,
                'tz3' => $tz,
                's' => $stationId,
                's2' => $stationId,
                'start' => MeasurementRepository::ts($start),
                'end' => MeasurementRepository::ts($end),
                'calm' => (string) $this->calmThreshold,
                'calm2' => (string) $this->calmThreshold,
                'interval' => $this->syncIntervalSeconds,
            ])->rowCount();
        });
    }

    /** Rebuilds every day that has measurements, in yearly chunks. */
    public function rebuildAll(int $stationId, MeasurementRepository $measurements): int
    {
        $first = $measurements->earliestTime($stationId);
        $last = $measurements->latestTime($stationId);
        if ($first === null || $last === null) {
            return 0;
        }

        $total = 0;
        $cursor = $first;
        while ($cursor <= $last) {
            $chunkEnd = min($last, $cursor->modify('+365 days'));
            $total += $this->rebuildDays($stationId, $cursor, $chunkEnd);
            $cursor = $chunkEnd->modify('+1 day');
        }

        return $total;
    }
}
