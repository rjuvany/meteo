<?php

declare(strict_types=1);

namespace Meteo\Repositories;

use Meteo\Database\Database;
use Meteo\Weather\Intervals;
use Meteo\Weather\Metrics;

/**
 * Range queries over weather_measurements with server-side aggregation.
 *
 * Metric names, columns, intervals and the time zone are validated
 * against allowlists before being placed in SQL; all user values are
 * bound parameters. Flagged values are excluded from aggregates.
 */
final class HistoryRepository
{
    /** Wind speed classes for the wind rose (km/h upper bounds). */
    public const array WIND_ROSE_BINS = [5, 12, 20, 29, 39];

    public function __construct(
        private readonly Database $db,
        private readonly \DateTimeZone $timezone,
        private readonly float $calmThreshold,
    ) {
    }

    /**
     * Time series for one or more metrics.
     *
     * @param list<string> $metrics
     * @return list<array<string, mixed>> rows: t (ISO string), n (count), <metric>, <metric>__min, <metric>__max
     */
    public function series(int $stationId, array $metrics, \DateTimeImmutable $from, \DateTimeImmutable $to, string $interval, int $limit): array
    {
        self::assertMetrics($metrics);
        $def = Intervals::get($interval);
        $source = $this->cleanSource($metrics);
        $params = ['s' => $stationId, 'from' => MeasurementRepository::ts($from), 'to' => MeasurementRepository::ts($to)];

        if ($interval === 'raw') {
            $select = implode(', ', array_map(static fn (string $m): string => "{$m}", $metrics));
            $sql = "SELECT measured_at AS t, 1 AS n, {$select}
                      FROM ({$source}) m
                     ORDER BY measured_at
                     LIMIT :limit";

            return $this->db->fetchAll($sql, $params + ['limit' => $limit]);
        }

        $tz = $this->tzLiteral();
        if ($def['local'] !== null) {
            $unit = $def['local'];
            $bucket = "date_trunc('{$unit}', measured_at AT TIME ZONE {$tz}) AT TIME ZONE {$tz}";
            $series = "SELECT g AT TIME ZONE {$tz} AS t
                         FROM generate_series(
                              date_trunc('{$unit}', CAST(:gfrom AS timestamptz) AT TIME ZONE {$tz}),
                              CAST(:gto AS timestamptz) AT TIME ZONE {$tz} - interval '1 second',
                              interval '1 {$unit}') g";
        } else {
            $step = $def['sql'];
            $bucket = "date_bin(interval '{$step}', measured_at, TIMESTAMPTZ '2000-01-01 00:00:00+00')";
            $series = "SELECT generate_series(
                              date_bin(interval '{$step}', CAST(:gfrom AS timestamptz), TIMESTAMPTZ '2000-01-01 00:00:00+00'),
                              CAST(:gto AS timestamptz) - interval '1 second',
                              interval '{$step}') AS t";
        }

        $aggregates = implode(",\n", array_map(fn (string $m): string => $this->aggregateSql($m), $metrics));
        $columns = [];
        foreach ($metrics as $m) {
            $columns[] = "d.{$m}";
            if (Metrics::get($m)['aggregation'] === 'avg') {
                $columns[] = "d.{$m}__min";
                $columns[] = "d.{$m}__max";
            }
        }

        $sql = "WITH buckets AS ({$series}),
                     data AS (
                        SELECT {$bucket} AS t, count(*) AS n,
                               {$aggregates}
                          FROM ({$source}) m
                         GROUP BY 1
                     )
                SELECT b.t, coalesce(d.n, 0) AS n, " . implode(', ', $columns) . "
                  FROM buckets b
                  LEFT JOIN data d ON d.t = b.t
                 ORDER BY b.t
                 LIMIT :limit";

        return $this->db->fetchAll($sql, $params + [
            'gfrom' => MeasurementRepository::ts($from),
            'gto' => MeasurementRepository::ts($to),
            'limit' => $limit,
        ]);
    }

    /**
     * Statistics for one metric over a range.
     *
     * @return array<string, mixed>
     */
    public function stats(int $stationId, string $metric, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        self::assertMetrics([$metric]);
        $source = $this->cleanSource([$metric]);
        $calm = (float) $this->calmThreshold;

        if (Metrics::get($metric)['aggregation'] === 'circular') {
            $row = $this->db->fetchOne(
                "SELECT count(wind_direction) AS count,
                        avg(sin(radians(wind_direction))) FILTER (WHERE coalesce(_ws, 0) >= {$calm}) AS s,
                        avg(cos(radians(wind_direction))) FILTER (WHERE coalesce(_ws, 0) >= {$calm}) AS c,
                        count(*) FILTER (WHERE wind_direction IS NOT NULL AND coalesce(_ws, 0) < {$calm}) AS calm
                   FROM ({$source}) m WHERE wind_direction IS NOT NULL",
                ['s' => $stationId, 'from' => MeasurementRepository::ts($from), 'to' => MeasurementRepository::ts($to)],
            ) ?? [];

            $sector = $this->db->fetchOne(
                "SELECT (floor(mod(wind_direction + 11.25, 360) / 22.5))::int AS sector, count(*) AS n
                   FROM ({$source}) m
                  WHERE wind_direction IS NOT NULL AND coalesce(_ws, 0) >= {$calm}
                  GROUP BY 1 ORDER BY n DESC, sector LIMIT 1",
                ['s' => $stationId, 'from' => MeasurementRepository::ts($from), 'to' => MeasurementRepository::ts($to)],
            );

            $s = isset($row['s']) ? (float) $row['s'] : null;
            $c = isset($row['c']) ? (float) $row['c'] : null;
            $mean = ($s !== null && $c !== null && (abs($s) > 1e-6 || abs($c) > 1e-6))
                ? fmod(rad2deg(atan2($s, $c)) + 360.0, 360.0)
                : null;

            return [
                'count' => (int) ($row['count'] ?? 0),
                'mean' => $mean,
                'calm' => (int) ($row['calm'] ?? 0),
                'prevailing_sector' => $sector === null ? null : (int) $sector['sector'],
            ];
        }

        $row = $this->db->fetchOne(
            "SELECT count({$metric}) AS count,
                    min({$metric}) AS min,
                    max({$metric}) AS max,
                    avg({$metric}) AS avg,
                    sum({$metric}) AS sum,
                    percentile_cont(0.5) WITHIN GROUP (ORDER BY {$metric}) AS median,
                    (array_agg(measured_at ORDER BY {$metric} ASC, measured_at) FILTER (WHERE {$metric} IS NOT NULL))[1] AS min_at,
                    (array_agg(measured_at ORDER BY {$metric} DESC, measured_at) FILTER (WHERE {$metric} IS NOT NULL))[1] AS max_at
               FROM ({$source}) m",
            ['s' => $stationId, 'from' => MeasurementRepository::ts($from), 'to' => MeasurementRepository::ts($to)],
        ) ?? [];

        return [
            'count' => (int) ($row['count'] ?? 0),
            'min' => self::f($row['min'] ?? null),
            'min_at' => $row['min_at'] ?? null,
            'max' => self::f($row['max'] ?? null),
            'max_at' => $row['max_at'] ?? null,
            'avg' => self::f($row['avg'] ?? null),
            'median' => self::f($row['median'] ?? null),
            'sum' => self::f($row['sum'] ?? null),
        ];
    }

    /** Observations stored in a range (any column). */
    public function countRows(int $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return (int) $this->db->fetchValue(
            'SELECT count(*) FROM weather_measurements
              WHERE station_id = :s AND measured_at >= CAST(:from AS timestamptz) AND measured_at < CAST(:to AS timestamptz)',
            ['s' => $stationId, 'from' => MeasurementRepository::ts($from), 'to' => MeasurementRepository::ts($to)],
        );
    }

    /**
     * Wind rose: frequency per 16 sectors × speed class.
     *
     * @return array{total: int, calm: int, counts: list<list<int>>}
     */
    public function windRose(int $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $source = $this->cleanSource(['wind_direction', 'wind_speed']);
        $calm = (float) $this->calmThreshold;
        $bins = implode(',', self::WIND_ROSE_BINS);

        $rows = $this->db->fetchAll(
            "SELECT (floor(mod(wind_direction + 11.25, 360) / 22.5))::int AS sector,
                    width_bucket(wind_speed, ARRAY[{$bins}]::real[]) AS bin,
                    count(*) AS n
               FROM ({$source}) m
              WHERE wind_direction IS NOT NULL AND wind_speed IS NOT NULL AND wind_speed >= {$calm}
              GROUP BY 1, 2",
            ['s' => $stationId, 'from' => MeasurementRepository::ts($from), 'to' => MeasurementRepository::ts($to)],
        );
        $calmCount = (int) $this->db->fetchValue(
            "SELECT count(*) FROM ({$source}) m WHERE wind_speed IS NOT NULL AND wind_speed < {$calm}",
            ['s' => $stationId, 'from' => MeasurementRepository::ts($from), 'to' => MeasurementRepository::ts($to)],
        );

        $counts = array_fill(0, 16, array_fill(0, count(self::WIND_ROSE_BINS) + 1, 0));
        $total = $calmCount;
        foreach ($rows as $row) {
            $sector = ((int) $row['sector']) % 16;
            $bin = min(count(self::WIND_ROSE_BINS), max(0, (int) $row['bin']));
            $counts[$sector][$bin] += (int) $row['n'];
            $total += (int) $row['n'];
        }

        return ['total' => $total, 'calm' => $calmCount, 'counts' => $counts];
    }

    /**
     * One page of raw observations for the data table.
     *
     * @param list<string> $metrics
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function page(
        int $stationId,
        array $metrics,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        string $sort,
        string $direction,
        int $page,
        int $pageSize,
    ): array {
        self::assertMetrics($metrics);
        if ($sort !== 'measured_at') {
            self::assertMetrics([$sort]);
            $sortColumn = Metrics::column($sort);
        } else {
            $sortColumn = 'measured_at';
        }
        $dir = strtolower($direction) === 'asc' ? 'ASC' : 'DESC';
        $columns = implode(', ', array_map(static fn (string $m): string => Metrics::column($m) . " AS {$m}", $metrics));
        $flagColumn = 'quality_flags';
        $params = ['s' => $stationId, 'from' => MeasurementRepository::ts($from), 'to' => MeasurementRepository::ts($to)];

        $rows = $this->db->fetchAll(
            "SELECT measured_at, {$columns}, {$flagColumn} AS flags
               FROM weather_measurements
              WHERE station_id = :s AND measured_at >= CAST(:from AS timestamptz) AND measured_at < CAST(:to AS timestamptz)
              ORDER BY {$sortColumn} {$dir} NULLS LAST, measured_at {$dir}
              LIMIT :limit OFFSET :offset",
            $params + ['limit' => $pageSize, 'offset' => ($page - 1) * $pageSize],
        );

        return ['rows' => $rows, 'total' => $this->countRows($stationId, $from, $to)];
    }

    /** Last time rain was recorded (increment > 0). */
    public function lastRainAt(int $stationId): ?string
    {
        $value = $this->db->fetchValue(
            'SELECT max(measured_at) FROM weather_measurements
              WHERE station_id = :s AND rainfall_increment > 0 AND quality_flags->>\'rainfall_increment\' IS DISTINCT FROM \'out_of_range\'',
            ['s' => $stationId],
        );

        return $value === null ? null : (string) $value;
    }

    /** Sum of rain increments in a range (NULL when no rain data at all). */
    public function rainSum(int $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to): ?float
    {
        $value = $this->db->fetchValue(
            'SELECT sum(rainfall_increment) FROM weather_measurements
              WHERE station_id = :s AND measured_at > CAST(:from AS timestamptz) AND measured_at <= CAST(:to AS timestamptz)
                AND quality_flags->>\'rainfall_increment\' IS DISTINCT FROM \'out_of_range\'',
            ['s' => $stationId, 'from' => MeasurementRepository::ts($from), 'to' => MeasurementRepository::ts($to)],
        );

        return self::f($value);
    }

    /**
     * Inner query exposing cleaned metric columns (flagged values → NULL)
     * aliased by metric name, plus _ws (wind speed) for calm filtering.
     *
     * @param list<string> $metrics
     */
    private function cleanSource(array $metrics): string
    {
        $parts = ['measured_at'];
        foreach (array_unique(array_merge($metrics, ['wind_speed'])) as $metric) {
            $column = Metrics::column($metric);
            $alias = $metric === 'wind_speed' && !in_array('wind_speed', $metrics, true) ? '_ws' : $metric;
            $parts[] = "CASE WHEN quality_flags->>'{$column}' IS NULL OR quality_flags->>'{$column}' = 'spans_gap' THEN {$column} END AS {$alias}";
        }
        if (in_array('wind_speed', $metrics, true)) {
            $parts[] = 'wind_speed AS _ws';
        }

        return 'SELECT ' . implode(', ', $parts) . '
                  FROM weather_measurements
                 WHERE station_id = :s
                   AND measured_at >= CAST(:from AS timestamptz)
                   AND measured_at < CAST(:to AS timestamptz)';
    }

    private function aggregateSql(string $metric): string
    {
        $calm = (float) $this->calmThreshold;

        return match (Metrics::get($metric)['aggregation']) {
            'avg' => "avg({$metric}) AS {$metric}, min({$metric}) AS {$metric}__min, max({$metric}) AS {$metric}__max",
            'max' => "max({$metric}) AS {$metric}",
            'sum' => "sum({$metric}) AS {$metric}",
            'circular' => "CASE WHEN count({$metric}) FILTER (WHERE coalesce(_ws, 0) >= {$calm}) = 0 THEN NULL
                           ELSE mod(cast(degrees(atan2(
                               avg(sin(radians({$metric}))) FILTER (WHERE coalesce(_ws, 0) >= {$calm}),
                               avg(cos(radians({$metric}))) FILTER (WHERE coalesce(_ws, 0) >= {$calm})
                           )) + 360 AS numeric), 360) END AS {$metric}",
            default => throw new \LogicException('Unsupported aggregation'),
        };
    }

    private function tzLiteral(): string
    {
        $name = $this->timezone->getName();
        if (!in_array($name, \DateTimeZone::listIdentifiers(), true) && $name !== 'UTC') {
            throw new \InvalidArgumentException('Invalid time zone');
        }

        return "'" . str_replace("'", "''", $name) . "'";
    }

    /** @param list<string> $metrics */
    private static function assertMetrics(array $metrics): void
    {
        if ($metrics === []) {
            throw new \InvalidArgumentException('At least one metric is required.');
        }
        foreach ($metrics as $metric) {
            if (!Metrics::exists($metric)) {
                throw new \InvalidArgumentException(sprintf('Unknown metric "%s".', $metric));
            }
        }
    }

    private static function f(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
