<?php

declare(strict_types=1);

namespace Meteo\Repositories;

use Meteo\Database\Database;
use Meteo\Models\Measurement;
use Meteo\Weather\Metrics;

/**
 * Write and point-read access to weather_measurements.
 * Range aggregation lives in HistoryRepository.
 */
final class MeasurementRepository
{
    /** Near-duplicate window: a row within ±150 s of another is skipped. */
    public const int DEDUP_TOLERANCE_SECONDS = 150;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Idempotent insert.
     *
     * - Exact timestamp already stored: realtime/demo rows update the
     *   existing row (same observation re-polled); history rows do nothing.
     * - Another row within ±DEDUP_TOLERANCE_SECONDS: skipped (the same
     *   observation reported through another channel).
     *
     * @return bool true if a new row was inserted
     */
    public function save(int $stationId, Measurement $m): bool
    {
        $columns = Metrics::MEASUREMENT_COLUMNS;
        $placeholders = [];
        $params = [
            'station_id' => $stationId,
            'measured_at' => self::ts($m->measuredAt),
            'station_id_dup' => $stationId,
            'measured_at_dup' => self::ts($m->measuredAt),
            'dup_from' => self::ts($m->measuredAt->modify('-' . self::DEDUP_TOLERANCE_SECONDS . ' seconds')),
            'dup_to' => self::ts($m->measuredAt->modify('+' . self::DEDUP_TOLERANCE_SECONDS . ' seconds')),
            'data_source' => $m->source,
            'resolution_seconds' => $m->resolutionSeconds,
            'derived_fields' => self::pgArray($m->derivedFields()),
            'quality_flags' => json_encode((object) $m->flags(), JSON_THROW_ON_ERROR),
            'raw_payload' => $m->rawPayload === null ? null : json_encode($m->rawPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ];
        foreach ($columns as $column) {
            $placeholders[] = ':' . $column;
            $value = $m->get($column);
            $params[$column] = $value === null ? null : (in_array($column, Metrics::INTEGER_COLUMNS, true) ? (int) $value : (string) $value);
        }

        $updates = array_map(static fn (string $c): string => "{$c} = EXCLUDED.{$c}", $columns);
        $onConflict = $m->source === 'history'
            ? 'DO NOTHING'
            : 'DO UPDATE SET ' . implode(', ', $updates) . ',
                data_source = EXCLUDED.data_source,
                derived_fields = EXCLUDED.derived_fields,
                quality_flags = EXCLUDED.quality_flags,
                raw_payload = COALESCE(EXCLUDED.raw_payload, weather_measurements.raw_payload)';

        $castColumns = array_map(
            static fn (string $c): string => in_array($c, Metrics::INTEGER_COLUMNS, true) ? "CAST(:{$c} AS integer)" : "CAST(:{$c} AS real)",
            $columns,
        );

        $sql = sprintf(
            'INSERT INTO weather_measurements
                (station_id, measured_at, %1$s, data_source, resolution_seconds, derived_fields, quality_flags, raw_payload)
             SELECT CAST(:station_id AS integer), CAST(:measured_at AS timestamptz), %2$s,
                    :data_source, CAST(:resolution_seconds AS integer), CAST(:derived_fields AS text[]),
                    CAST(:quality_flags AS jsonb), CAST(:raw_payload AS jsonb)
             WHERE NOT EXISTS (
                SELECT 1 FROM weather_measurements
                 WHERE station_id = CAST(:station_id_dup AS integer)
                   AND measured_at BETWEEN CAST(:dup_from AS timestamptz) AND CAST(:dup_to AS timestamptz)
                   AND measured_at <> CAST(:measured_at_dup AS timestamptz)
             )
             ON CONFLICT (station_id, measured_at) %3$s
             RETURNING (xmax = 0) AS inserted',
            implode(', ', $columns),
            implode(', ', $castColumns),
            $onConflict,
        );

        $row = $this->db->fetchOne($sql, $params);

        return $row !== null && filter_var($row['inserted'], FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Fast multi-row insert for bulk loads (demo seeding). Exact duplicates
     * are ignored; no near-duplicate check.
     *
     * @param list<Measurement> $batch
     * @return int rows inserted
     */
    public function saveBatch(int $stationId, array $batch): int
    {
        if ($batch === []) {
            return 0;
        }
        $columns = array_merge(['station_id', 'measured_at'], Metrics::MEASUREMENT_COLUMNS, ['data_source', 'resolution_seconds', 'derived_fields', 'quality_flags']);
        $rows = [];
        $params = [];
        foreach ($batch as $i => $m) {
            $placeholders = [];
            $values = ['station_id' => $stationId, 'measured_at' => self::ts($m->measuredAt)];
            foreach (Metrics::MEASUREMENT_COLUMNS as $column) {
                $v = $m->get($column);
                $values[$column] = $v === null ? null : (in_array($column, Metrics::INTEGER_COLUMNS, true) ? (int) $v : (string) $v);
            }
            $values['data_source'] = $m->source;
            $values['resolution_seconds'] = $m->resolutionSeconds;
            $values['derived_fields'] = self::pgArray($m->derivedFields());
            $values['quality_flags'] = json_encode((object) $m->flags(), JSON_THROW_ON_ERROR);

            foreach ($values as $column => $value) {
                $name = "p{$i}_{$column}";
                $params[$name] = $value;
                $placeholders[] = match (true) {
                    $column === 'measured_at' => "CAST(:{$name} AS timestamptz)",
                    $column === 'derived_fields' => "CAST(:{$name} AS text[])",
                    $column === 'quality_flags' => "CAST(:{$name} AS jsonb)",
                    $column === 'data_source' => ":{$name}",
                    in_array($column, ['station_id', 'resolution_seconds'], true), in_array($column, Metrics::INTEGER_COLUMNS, true) => "CAST(:{$name} AS integer)",
                    default => "CAST(:{$name} AS real)",
                };
            }
            $rows[] = '(' . implode(', ', $placeholders) . ')';
        }

        $sql = 'INSERT INTO weather_measurements (' . implode(', ', $columns) . ') VALUES '
            . implode(', ', $rows)
            . ' ON CONFLICT (station_id, measured_at) DO NOTHING';

        return $this->db->run($sql, $params)->rowCount();
    }

    /** @return array<string, mixed>|null */
    public function latest(int $stationId): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM weather_measurements WHERE station_id = :s ORDER BY measured_at DESC LIMIT 1',
            ['s' => $stationId],
        );
    }

    /**
     * Latest row at or before a time (e.g. "3 hours ago" for trends),
     * within a search window.
     *
     * @return array<string, mixed>|null
     */
    public function nearestBefore(int $stationId, \DateTimeImmutable $at, int $windowSeconds = 1800): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM weather_measurements
              WHERE station_id = :s
                AND measured_at <= CAST(:at AS timestamptz)
                AND measured_at > CAST(:from AS timestamptz)
              ORDER BY measured_at DESC LIMIT 1',
            [
                's' => $stationId,
                'at' => self::ts($at),
                'from' => self::ts($at->modify("-{$windowSeconds} seconds")),
            ],
        );
    }

    public function latestTime(int $stationId): ?\DateTimeImmutable
    {
        $value = $this->db->fetchValue(
            'SELECT max(measured_at) FROM weather_measurements WHERE station_id = :s',
            ['s' => $stationId],
        );

        return $value ? new \DateTimeImmutable((string) $value) : null;
    }

    public function earliestTime(int $stationId): ?\DateTimeImmutable
    {
        $value = $this->db->fetchValue(
            'SELECT min(measured_at) FROM weather_measurements WHERE station_id = :s',
            ['s' => $stationId],
        );

        return $value ? new \DateTimeImmutable((string) $value) : null;
    }

    public function count(int $stationId): int
    {
        return (int) $this->db->fetchValue('SELECT count(*) FROM weather_measurements WHERE station_id = :s', ['s' => $stationId]);
    }

    /**
     * Rain counters for increment recomputation.
     *
     * @return list<array{id: int, measured_at: \DateTimeImmutable, counters: array<string, ?float>, increment: ?float, flags: array<string, string>}>
     */
    public function rainCounters(int $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, measured_at, rainfall_yearly, rainfall_monthly, rainfall_daily, rainfall_increment, quality_flags
               FROM weather_measurements
              WHERE station_id = :s AND measured_at >= CAST(:from AS timestamptz) AND measured_at <= CAST(:to AS timestamptz)
              ORDER BY measured_at',
            ['s' => $stationId, 'from' => self::ts($from), 'to' => self::ts($to)],
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'measured_at' => new \DateTimeImmutable((string) $r['measured_at']),
            'counters' => [
                'rainfall_yearly' => self::floatOrNull($r['rainfall_yearly']),
                'rainfall_monthly' => self::floatOrNull($r['rainfall_monthly']),
                'rainfall_daily' => self::floatOrNull($r['rainfall_daily']),
            ],
            'increment' => self::floatOrNull($r['rainfall_increment']),
            'flags' => (array) json_decode((string) $r['quality_flags'], true),
        ], $rows);
    }

    /**
     * Last observation strictly before $before that carries a rain counter.
     *
     * @return array{measured_at: \DateTimeImmutable, counters: array<string, ?float>}|null
     */
    public function previousRainCounters(int $stationId, \DateTimeImmutable $before): ?array
    {
        $r = $this->db->fetchOne(
            'SELECT measured_at, rainfall_yearly, rainfall_monthly, rainfall_daily
               FROM weather_measurements
              WHERE station_id = :s AND measured_at < CAST(:before AS timestamptz)
                AND measured_at > CAST(:before2 AS timestamptz) - interval \'45 days\'
                AND (rainfall_yearly IS NOT NULL OR rainfall_monthly IS NOT NULL OR rainfall_daily IS NOT NULL)
              ORDER BY measured_at DESC LIMIT 1',
            ['s' => $stationId, 'before' => self::ts($before), 'before2' => self::ts($before)],
        );
        if ($r === null) {
            return null;
        }

        return [
            'measured_at' => new \DateTimeImmutable((string) $r['measured_at']),
            'counters' => [
                'rainfall_yearly' => self::floatOrNull($r['rainfall_yearly']),
                'rainfall_monthly' => self::floatOrNull($r['rainfall_monthly']),
                'rainfall_daily' => self::floatOrNull($r['rainfall_daily']),
            ],
        ];
    }

    /** @param array<string, string> $flags */
    public function updateRainIncrement(int $id, ?float $increment, array $flags): void
    {
        $this->db->run(
            'UPDATE weather_measurements
                SET rainfall_increment = CAST(:inc AS real),
                    quality_flags = CAST(:flags AS jsonb)
              WHERE id = :id',
            [
                'inc' => $increment === null ? null : (string) $increment,
                'flags' => json_encode((object) $flags, JSON_THROW_ON_ERROR),
                'id' => $id,
            ],
        );
    }

    /**
     * Gaps longer than $minGapSeconds within a window, for backfill.
     *
     * @return list<array{from: \DateTimeImmutable, to: \DateTimeImmutable}>
     */
    public function findGaps(int $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to, int $minGapSeconds): array
    {
        $rows = $this->db->fetchAll(
            'WITH bounds AS (
                SELECT CAST(:from AS timestamptz) AS measured_at
                UNION ALL
                SELECT measured_at FROM weather_measurements
                 WHERE station_id = :s AND measured_at > CAST(:from2 AS timestamptz) AND measured_at < CAST(:to AS timestamptz)
                UNION ALL
                SELECT CAST(:to2 AS timestamptz)
             ), ordered AS (
                SELECT measured_at, lead(measured_at) OVER (ORDER BY measured_at) AS next_at FROM bounds
             )
             SELECT measured_at AS gap_from, next_at AS gap_to
               FROM ordered
              WHERE next_at IS NOT NULL AND next_at - measured_at > make_interval(secs => :gap)
              ORDER BY measured_at',
            [
                'from' => self::ts($from), 'from2' => self::ts($from),
                'to' => self::ts($to), 'to2' => self::ts($to),
                's' => $stationId, 'gap' => $minGapSeconds,
            ],
        );

        return array_map(static fn (array $r): array => [
            'from' => new \DateTimeImmutable((string) $r['gap_from']),
            'to' => new \DateTimeImmutable((string) $r['gap_to']),
        ], $rows);
    }

    /** Removes raw payloads older than the retention period. Returns rows updated. */
    public function purgeRawPayloads(int $retentionDays): int
    {
        if ($retentionDays <= 0) {
            return 0;
        }

        return $this->db->run(
            'UPDATE weather_measurements SET raw_payload = NULL
              WHERE raw_payload IS NOT NULL AND measured_at < now() - make_interval(days => :d)',
            ['d' => $retentionDays],
        )->rowCount();
    }

    public static function ts(\DateTimeInterface $at): string
    {
        return \DateTimeImmutable::createFromInterface($at)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s\Z');
    }

    /** @param list<string> $values */
    private static function pgArray(array $values): string
    {
        $escaped = array_map(
            static fn (string $v): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"',
            $values,
        );

        return '{' . implode(',', $escaped) . '}';
    }

    private static function floatOrNull(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
