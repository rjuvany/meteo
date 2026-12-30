<?php

declare(strict_types=1);

namespace Meteo\Repositories;

use Meteo\Database\Database;

final class SyncLogRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function start(?int $stationId, string $command): int
    {
        return (int) $this->db->fetchValue(
            'INSERT INTO weather_sync_logs (station_id, command) VALUES (:s, :c) RETURNING id',
            ['s' => $stationId, 'c' => $command],
        );
    }

    /**
     * @param array{http_requests?: int, records_fetched?: int, records_inserted?: int, records_skipped?: int,
     *              latest_measured_at?: ?\DateTimeImmutable, error_message?: ?string, details?: array<string, mixed>} $stats
     */
    public function finish(int $id, string $status, array $stats = []): void
    {
        $latest = $stats['latest_measured_at'] ?? null;
        $this->db->run(
            'UPDATE weather_sync_logs SET
                status = :status,
                finished_at = now(),
                http_requests = :req,
                records_fetched = :fetched,
                records_inserted = :inserted,
                records_skipped = :skipped,
                latest_measured_at = CAST(:latest AS timestamptz),
                error_message = :error,
                details = CAST(:details AS jsonb)
              WHERE id = :id',
            [
                'status' => $status,
                'req' => $stats['http_requests'] ?? 0,
                'fetched' => $stats['records_fetched'] ?? 0,
                'inserted' => $stats['records_inserted'] ?? 0,
                'skipped' => $stats['records_skipped'] ?? 0,
                'latest' => $latest ? MeasurementRepository::ts($latest) : null,
                'error' => isset($stats['error_message']) ? mb_substr((string) $stats['error_message'], 0, 2000) : null,
                'details' => json_encode((object) ($stats['details'] ?? []), JSON_THROW_ON_ERROR),
                'id' => $id,
            ],
        );
    }

    /** @return array<string, mixed>|null */
    public function lastSuccessful(?int $stationId, string $command = 'weather:sync'): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM weather_sync_logs
              WHERE station_id IS NOT DISTINCT FROM CAST(:s AS integer) AND command = :c AND status IN (\'success\', \'partial\')
              ORDER BY started_at DESC LIMIT 1',
            ['s' => $stationId, 'c' => $command],
        );
    }

    /** @return array<string, mixed>|null */
    public function last(?int $stationId, string $command = 'weather:sync'): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM weather_sync_logs
              WHERE station_id IS NOT DISTINCT FROM CAST(:s AS integer) AND command = :c
              ORDER BY started_at DESC LIMIT 1',
            ['s' => $stationId, 'c' => $command],
        );
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit = 10): array
    {
        return $this->db->fetchAll(
            'SELECT id, station_id, command, status, started_at, finished_at, http_requests,
                    records_fetched, records_inserted, records_skipped, latest_measured_at, error_message
               FROM weather_sync_logs ORDER BY started_at DESC LIMIT :l',
            ['l' => $limit],
        );
    }

    /** Marks runs left in "running" state by a crashed process. */
    public function closeStale(int $olderThanSeconds = 3600): int
    {
        return $this->db->run(
            'UPDATE weather_sync_logs SET status = \'failed\', finished_at = now(), error_message = \'Interrupted\'
              WHERE status = \'running\' AND started_at < now() - make_interval(secs => :s)',
            ['s' => $olderThanSeconds],
        )->rowCount();
    }
}
