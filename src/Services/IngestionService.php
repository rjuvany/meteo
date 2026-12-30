<?php

declare(strict_types=1);

namespace Meteo\Services;

use Meteo\Models\Observation;
use Meteo\Repositories\MeasurementRepository;
use Meteo\Repositories\SensorRepository;
use Meteo\Weather\DerivedValues;
use Meteo\Weather\QualityControl;

/**
 * Stores parsed observations: derived values → quality checks → idempotent
 * insert → auxiliary sensor readings. Rain increments are recomputed by
 * the caller over the affected range (see RainfallService).
 */
final class IngestionService
{
    public function __construct(
        private readonly MeasurementRepository $measurements,
        private readonly SensorRepository $sensors,
        private readonly DerivedValues $derived,
        private readonly QualityControl $quality,
    ) {
    }

    /**
     * @param iterable<Observation> $observations sorted by time ascending
     * @return array{fetched: int, inserted: int, skipped: int, sensor_readings: int,
     *               first: ?\DateTimeImmutable, last: ?\DateTimeImmutable, warnings: list<string>}
     */
    public function ingest(int $stationId, iterable $observations): array
    {
        $stats = ['fetched' => 0, 'inserted' => 0, 'skipped' => 0, 'sensor_readings' => 0, 'first' => null, 'last' => null, 'warnings' => []];
        $previous = null;

        foreach ($observations as $observation) {
            $m = $observation->measurement;
            $stats['fetched']++;

            $this->derived->apply($m);
            $this->quality->check($m);
            if ($previous !== null) {
                $this->quality->checkStep($m, $previous, $m->measuredAt->getTimestamp() - $previous->measuredAt->getTimestamp());
            }

            if (!$m->hasData()) {
                $stats['skipped']++;
                continue;
            }

            if ($this->measurements->save($stationId, $m)) {
                $stats['inserted']++;
            } else {
                $stats['skipped']++;
            }

            if ($observation->sensorReadings !== []) {
                $stats['sensor_readings'] += $this->sensors->saveReadings($stationId, $observation->sensorReadings);
            }

            foreach ($observation->warnings as $warning) {
                $stats['warnings'][$warning] = $warning;
            }

            $stats['first'] ??= $m->measuredAt;
            if ($stats['last'] === null || $m->measuredAt > $stats['last']) {
                $stats['last'] = $m->measuredAt;
            }
            if ($stats['first'] > $m->measuredAt) {
                $stats['first'] = $m->measuredAt;
            }
            $previous = $m;
        }

        $stats['warnings'] = array_values($stats['warnings']);

        return $stats;
    }
}
