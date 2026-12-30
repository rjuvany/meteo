<?php

declare(strict_types=1);

namespace Meteo\Services;

use Meteo\Repositories\StationRepository;
use Meteo\Support\Config;

/**
 * Resolves which station the web application reads: the demo station in
 * DEMO_MODE, the main station otherwise. Demo and production data are
 * never mixed.
 */
final class StationContext
{
    /** @var array<string, mixed>|null|false */
    private array|null|false $station = false;

    public function __construct(
        private readonly Config $config,
        private readonly StationRepository $stations,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function station(): ?array
    {
        if ($this->station === false) {
            $code = $this->config->isDemo() ? StationRepository::DEMO_CODE : StationRepository::MAIN_CODE;
            $row = $this->stations->findByCode($code);
            // Defence in depth: never serve a demo station outside demo mode.
            if ($row !== null && (bool) $row['is_demo'] !== $this->config->isDemo()) {
                $row = null;
            }
            $this->station = $row;
        }

        return $this->station;
    }

    public function id(): ?int
    {
        $station = $this->station();

        return $station === null ? null : (int) $station['id'];
    }

    public function isDemo(): bool
    {
        return $this->config->isDemo();
    }
}
