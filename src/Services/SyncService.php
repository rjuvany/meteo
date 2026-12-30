<?php

declare(strict_types=1);

namespace Meteo\Services;

use Meteo\Models\Observation;
use Meteo\Repositories\MeasurementRepository;
use Meteo\Repositories\SensorRepository;
use Meteo\Repositories\StationRepository;
use Meteo\Repositories\SyncLogRepository;
use Meteo\Support\Config;
use Meteo\Weather\DerivedValues;
use Meteo\Weather\Demo\DemoGenerator;
use Meteo\Weather\Ecowitt\EcowittClient;
use Meteo\Weather\Ecowitt\EcowittException;
use Meteo\Weather\Ecowitt\EcowittParser;
use Meteo\Weather\QualityControl;
use Psr\Log\LoggerInterface;

/**
 * Orchestrates data collection: real-time sync, initial history import,
 * gap backfill and demo data generation. Every run is recorded in
 * weather_sync_logs. Callers hold the SyncLock.
 */
final class SyncService
{
    /** History resolutions tried in order when a window returns nothing. */
    private const array CYCLE_FALLBACK = ['5min', '30min', '4hour', '1day'];

    public function __construct(
        private readonly Config $config,
        private readonly StationRepository $stations,
        private readonly MeasurementRepository $measurements,
        private readonly SensorRepository $sensors,
        private readonly SyncLogRepository $logs,
        private readonly IngestionService $ingestion,
        private readonly RainfallService $rainfall,
        private readonly AggregationService $aggregation,
        private readonly EcowittParser $parser,
        private readonly LoggerInterface $logger,
        private readonly ?EcowittClient $client = null,
    ) {
    }

    /** @return array<string, mixed> active station row (created from config if needed) */
    public function station(): array
    {
        return $this->stations->ensure($this->config, $this->config->isDemo());
    }

    /**
     * Fetches and stores the latest observation.
     *
     * @return array<string, mixed> run statistics
     */
    public function syncLatest(): array
    {
        $station = $this->station();
        $stationId = (int) $station['id'];
        $this->logs->closeStale();
        $logId = $this->logs->start($stationId, 'weather:sync');

        try {
            if ($this->config->isDemo()) {
                $generator = $this->demoGenerator();
                $generator->resume($this->measurements->latest($stationId));
                $observation = $generator->current(new \DateTimeImmutable('now'));
                $observations = $observation ? [$observation] : [];
                $requests = 0;
            } else {
                $client = $this->requireClient();
                $before = $client->requestCount();
                $response = $client->realTime();
                $requests = $client->requestCount() - $before;
                if ($response['data'] === []) {
                    throw new EcowittException('The real-time response contained no data');
                }
                $observations = [$this->parser->parseRealTime($response['data'], $response['time'])];
                $this->recordDiscovery($stationId, $response['data']);
            }

            $stats = $this->ingestion->ingest($stationId, $observations);
            $this->afterIngest($stationId, $stats['first'], $stats['last']);

            $status = $stats['fetched'] > 0 ? 'success' : 'partial';
            $this->logs->finish($logId, $status, [
                'http_requests' => $requests,
                'records_fetched' => $stats['fetched'],
                'records_inserted' => $stats['inserted'],
                'records_skipped' => $stats['skipped'],
                'latest_measured_at' => $stats['last'],
                'details' => ['sensor_readings' => $stats['sensor_readings'], 'warnings' => $stats['warnings']],
            ]);

            return ['status' => $status] + $stats + ['http_requests' => $requests];
        } catch (\Throwable $e) {
            $this->fail($logId, $e);
            throw $e;
        }
    }

    /**
     * Imports history from $from to $to in ≤24 h windows.
     *
     * @param null|callable(string): void $progress
     * @return array<string, mixed>
     */
    public function importHistory(\DateTimeImmutable $from, \DateTimeImmutable $to, string $command = 'weather:import', ?callable $progress = null): array
    {
        $station = $this->station();
        $stationId = (int) $station['id'];
        $logId = $this->logs->start($stationId, $command);
        $totals = ['fetched' => 0, 'inserted' => 0, 'skipped' => 0, 'windows' => 0, 'empty_windows' => 0, 'errors' => 0];
        $client = $this->requireClient();
        $startRequests = $client->requestCount();
        $first = null;
        $last = null;
        $lastError = null;

        try {
            $windowStart = $from;
            while ($windowStart < $to) {
                $windowEnd = min($to, $windowStart->modify('+24 hours'));
                $totals['windows']++;

                try {
                    [$observations, $cycle] = $this->fetchHistoryWindow($client, $windowStart, $windowEnd);
                } catch (EcowittException $e) {
                    if ($e->isCredentialError()) {
                        throw $e;
                    }
                    $totals['errors']++;
                    $lastError = $e->getMessage();
                    $progress && $progress(sprintf('%s → %s: %s', $this->local($windowStart), $this->local($windowEnd), $e->getMessage()));
                    $windowStart = $windowEnd;
                    continue;
                }

                if ($observations === []) {
                    $totals['empty_windows']++;
                    $progress && $progress(sprintf('%s → %s: no data', $this->local($windowStart), $this->local($windowEnd)));
                } else {
                    $stats = $this->ingestion->ingest($stationId, $observations);
                    $totals['fetched'] += $stats['fetched'];
                    $totals['inserted'] += $stats['inserted'];
                    $totals['skipped'] += $stats['skipped'];
                    $first = $first === null || ($stats['first'] && $stats['first'] < $first) ? $stats['first'] : $first;
                    $last = $last === null || ($stats['last'] && $stats['last'] > $last) ? $stats['last'] : $last;
                    $progress && $progress(sprintf(
                        '%s → %s: %d records (%s), %d new',
                        $this->local($windowStart),
                        $this->local($windowEnd),
                        $stats['fetched'],
                        $cycle,
                        $stats['inserted'],
                    ));
                }

                $windowStart = $windowEnd;
            }

            $this->afterIngest($stationId, $first, $last);

            $status = $totals['errors'] > 0 ? 'partial' : 'success';
            $this->logs->finish($logId, $status, [
                'http_requests' => $client->requestCount() - $startRequests,
                'records_fetched' => $totals['fetched'],
                'records_inserted' => $totals['inserted'],
                'records_skipped' => $totals['skipped'],
                'latest_measured_at' => $last,
                'error_message' => $lastError,
                'details' => $totals + ['from' => $from->format(DATE_ATOM), 'to' => $to->format(DATE_ATOM)],
            ]);

            return ['status' => $status, 'http_requests' => $client->requestCount() - $startRequests] + $totals;
        } catch (\Throwable $e) {
            $this->fail($logId, $e);
            throw $e;
        }
    }

    /**
     * Finds gaps in the last $days days and fills them from history.
     *
     * @param null|callable(string): void $progress
     * @return array<string, mixed>
     */
    public function backfill(int $days, ?callable $progress = null): array
    {
        $station = $this->station();
        $stationId = (int) $station['id'];
        $now = new \DateTimeImmutable('now');
        $minGap = (int) round($this->config->int('weather.sync_interval') * 2.5);
        $gaps = $this->measurements->findGaps($stationId, $now->modify("-{$days} days"), $now, $minGap);

        // Skip the trailing "gap" that is just the time since the last sync.
        $gaps = array_values(array_filter(
            $gaps,
            fn (array $g): bool => $now->getTimestamp() - $g['to']->getTimestamp() > $minGap || $g['to']->getTimestamp() - $g['from']->getTimestamp() > 3600,
        ));

        $result = ['gaps' => count($gaps), 'fetched' => 0, 'inserted' => 0, 'skipped' => 0, 'windows' => 0, 'errors' => 0, 'status' => 'success'];
        if ($gaps === []) {
            $progress && $progress('No gaps found.');
            $logId = $this->logs->start($stationId, 'weather:backfill');
            $this->logs->finish($logId, 'success', ['details' => ['gaps' => 0, 'days' => $days]]);

            return $result;
        }

        foreach ($gaps as $gap) {
            $progress && $progress(sprintf('Gap %s → %s', $this->local($gap['from']), $this->local($gap['to'])));
            $r = $this->importHistory($gap['from'], $gap['to'], 'weather:backfill', $progress);
            foreach (['fetched', 'inserted', 'skipped', 'windows', 'errors'] as $key) {
                $result[$key] += (int) ($r[$key] ?? 0);
            }
            if (($r['status'] ?? '') !== 'success') {
                $result['status'] = 'partial';
            }
        }

        return $result;
    }

    /**
     * Seeds the isolated demo station with synthetic history.
     *
     * @param null|callable(string): void $progress
     * @return array{inserted: int, days: int}
     */
    public function seedDemo(int $months, ?callable $progress = null): array
    {
        $station = $this->stations->ensure($this->config, true);
        $stationId = (int) $station['id'];
        $logId = $this->logs->start($stationId, 'weather:demo-seed');
        $tz = $this->config->timezone();

        $end = new \DateTimeImmutable('now');
        $start = (new \DateTimeImmutable('today', $tz))->modify("-{$months} months");
        $generator = $this->demoGenerator();
        $derived = new DerivedValues();
        $quality = new QualityControl();

        $batch = [];
        $inserted = 0;
        $sensorBatch = [];
        $currentMonth = null;

        try {
            foreach ($generator->generate($start, $end) as $ts => $observation) {
                $m = $observation->measurement;
                $derived->apply($m);
                $quality->check($m);
                $batch[] = $m;

                // Keep auxiliary sensor history hourly to bound seed size.
                if ($ts % 3600 === 0) {
                    $sensorBatch = array_merge($sensorBatch, $observation->sensorReadings);
                }

                if (count($batch) >= 250) {
                    $inserted += $this->measurements->saveBatch($stationId, $batch);
                    $batch = [];
                }
                if (count($sensorBatch) >= 500) {
                    $this->sensors->saveReadings($stationId, $sensorBatch);
                    $sensorBatch = [];
                }

                $month = $m->measuredAt->setTimezone($tz)->format('Y-m');
                if ($month !== $currentMonth) {
                    $currentMonth = $month;
                    $progress && $progress('Generating ' . $month . '…');
                }
            }
            $inserted += $this->measurements->saveBatch($stationId, $batch);
            $this->sensors->saveReadings($stationId, $sensorBatch);

            $progress && $progress('Computing rainfall increments…');
            $this->rainfall->recompute($stationId, $start, $end);
            $progress && $progress('Building daily summaries…');
            $days = $this->aggregation->rebuildDays($stationId, $start, $end);

            $this->logs->finish($logId, 'success', [
                'records_fetched' => $inserted,
                'records_inserted' => $inserted,
                'latest_measured_at' => $end,
                'details' => ['months' => $months, 'days' => $days],
            ]);

            return ['inserted' => $inserted, 'days' => $days];
        } catch (\Throwable $e) {
            $this->fail($logId, $e);
            throw $e;
        }
    }

    /**
     * @return array{0: array<int, Observation>, 1: string}
     */
    private function fetchHistoryWindow(EcowittClient $client, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        foreach (self::CYCLE_FALLBACK as $cycle) {
            try {
                $data = $client->history($start, $end, $cycle);
            } catch (EcowittException $e) {
                if ($e->isInvalidCycleType() || $e->isNoData()) {
                    continue;
                }
                throw $e;
            }
            $observations = $this->parser->parseHistory($data, $cycle);
            // Keep only the requested window (the API may pad results).
            $observations = array_filter(
                $observations,
                static fn (int $ts): bool => $ts >= $start->getTimestamp() && $ts <= $end->getTimestamp(),
                ARRAY_FILTER_USE_KEY,
            );
            if ($observations !== []) {
                return [$observations, $cycle];
            }
        }

        return [[], 'none'];
    }

    private function afterIngest(int $stationId, ?\DateTimeImmutable $first, ?\DateTimeImmutable $last): void
    {
        if ($first === null || $last === null) {
            return;
        }
        // Rows after the inserted range may need new increments too.
        $this->rainfall->recompute($stationId, $first->modify('-1 hour'), $last->modify('+1 day'));
        $this->aggregation->rebuildDays($stationId, $first, $last);

        $retention = $this->config->int('weather.raw_retention_days');
        if ($retention > 0 && random_int(1, 50) === 1) {
            $this->measurements->purgeRawPayloads($retention);
        }
    }

    /** @param array<string, mixed> $data */
    private function recordDiscovery(int $stationId, array $data): void
    {
        $groups = array_keys(array_filter($data, 'is_array'));
        sort($groups);
        $this->stations->updateMetadata($stationId, ['groups' => $groups, 'discovered_at' => gmdate(DATE_ATOM)]);
    }

    private function requireClient(): EcowittClient
    {
        if ($this->client === null) {
            throw new EcowittException('The Ecowitt client is not available.');
        }
        $missing = $this->config->missingEcowittSettings();
        if ($missing !== []) {
            throw new EcowittException('Missing Ecowitt configuration: ' . implode(', ', $missing));
        }

        return $this->client;
    }

    private function demoGenerator(): DemoGenerator
    {
        return new DemoGenerator(
            $this->config->float('station.latitude'),
            $this->config->float('station.longitude'),
            $this->config->timezone(),
        );
    }

    private function fail(int $logId, \Throwable $e): void
    {
        $this->logger->error('Synchronisation failed', ['exception' => $e]);
        try {
            $this->logs->finish($logId, 'failed', ['error_message' => $e->getMessage()]);
        } catch (\Throwable) {
            // The database may be the failing component.
        }
    }

    private function local(\DateTimeImmutable $at): string
    {
        return $at->setTimezone($this->config->timezone())->format('Y-m-d H:i');
    }
}
