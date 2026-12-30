<?php

declare(strict_types=1);

namespace Meteo\Models;

/** A parsed station observation: core measurement plus auxiliary sensor readings. */
final class Observation
{
    /**
     * @param list<SensorReading> $sensorReadings
     * @param list<string> $warnings
     */
    public function __construct(
        public readonly Measurement $measurement,
        public array $sensorReadings = [],
        public array $warnings = [],
    ) {
    }
}
