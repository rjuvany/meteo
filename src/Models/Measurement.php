<?php

declare(strict_types=1);

namespace Meteo\Models;

use Meteo\Weather\Metrics;

/**
 * One normalised observation ready to be stored in weather_measurements.
 */
final class Measurement
{
    /** @var array<string, float|int|null> */
    private array $values = [];

    /** @var list<string> */
    private array $derived = [];

    /** @var array<string, string> column => reason */
    private array $flags = [];

    /**
     * @param array<string, mixed>|null $rawPayload
     */
    public function __construct(
        public readonly \DateTimeImmutable $measuredAt,
        public readonly string $source = 'realtime',
        public readonly ?int $resolutionSeconds = null,
        public ?array $rawPayload = null,
    ) {
        if (!in_array($source, ['realtime', 'history', 'demo'], true)) {
            throw new \InvalidArgumentException('Invalid data source ' . $source);
        }
    }

    public function set(string $column, float|int|null $value, bool $derived = false): void
    {
        if (!in_array($column, Metrics::MEASUREMENT_COLUMNS, true)) {
            throw new \InvalidArgumentException('Unknown measurement column ' . $column);
        }
        if ($value !== null && is_float($value) && !is_finite($value)) {
            $value = null;
        }
        if ($value !== null && in_array($column, Metrics::INTEGER_COLUMNS, true)) {
            $value = (int) round((float) $value);
        }
        $this->values[$column] = $value;

        if ($derived && $value !== null) {
            if (!in_array($column, $this->derived, true)) {
                $this->derived[] = $column;
            }
        } else {
            $this->derived = array_values(array_diff($this->derived, [$column]));
        }
    }

    public function get(string $column): float|int|null
    {
        return $this->values[$column] ?? null;
    }

    public function float(string $column): ?float
    {
        $value = $this->values[$column] ?? null;

        return $value === null ? null : (float) $value;
    }

    public function has(string $column): bool
    {
        return ($this->values[$column] ?? null) !== null;
    }

    /** @return array<string, float|int|null> */
    public function values(): array
    {
        return $this->values;
    }

    /** True when at least one observation column is present. */
    public function hasData(): bool
    {
        foreach ($this->values as $value) {
            if ($value !== null) {
                return true;
            }
        }

        return false;
    }

    public function flag(string $column, string $reason): void
    {
        $this->flags[$column] = $reason;
    }

    /** @return array<string, string> */
    public function flags(): array
    {
        return $this->flags;
    }

    /** @return list<string> */
    public function derivedFields(): array
    {
        return $this->derived;
    }

    public function isDerived(string $column): bool
    {
        return in_array($column, $this->derived, true);
    }
}
