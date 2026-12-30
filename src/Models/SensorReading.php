<?php

declare(strict_types=1);

namespace Meteo\Models;

/** A reading from an auxiliary sensor (extra channels, soil, battery...). */
final readonly class SensorReading
{
    public function __construct(
        public string $sensorKey,
        public string $sensorType,
        public ?int $channel,
        public string $metric,
        public ?float $value,
        public string $unit,
        public \DateTimeImmutable $measuredAt,
    ) {
    }
}
