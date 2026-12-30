<?php

declare(strict_types=1);

namespace Meteo\Commands;

final class ImportCommand extends LockedCommand
{
    public static function name(): string
    {
        return 'weather:import';
    }

    public static function description(): string
    {
        return 'Initial import of historical data from the Ecowitt history API';
    }

    public static function options(): array
    {
        return [
            'days=N' => 'Import the last N days (default 30, max 3650)',
            'from=DATE' => 'Start date (YYYY-MM-DD, local time); overrides --days',
            'to=DATE' => 'End date (default: now)',
        ];
    }

    protected function handleLocked(): int
    {
        if ($this->app->config()->isDemo()) {
            $this->error('DEMO_MODE is enabled: use "weather:demo-seed" to generate demo history.');

            return self::FAILURE;
        }

        $to = $this->dateOption('to') ?? new \DateTimeImmutable('now');
        $from = $this->dateOption('from') ?? $to->modify('-' . $this->intOption('days', 30, 1, 3650) . ' days');
        if ($from >= $to) {
            throw new \InvalidArgumentException('--from must be before --to.');
        }

        $this->line(sprintf('Importing %s → %s…', $from->format('Y-m-d H:i'), $to->format('Y-m-d H:i')));
        $result = $this->app->sync()->importHistory($from, $to, 'weather:import', fn (string $m) => $this->line('  ' . $m));

        $this->info(sprintf(
            'Import %s: %d windows (%d empty, %d errors), %d records, %d new, %d API calls',
            $result['status'],
            $result['windows'],
            $result['empty_windows'],
            $result['errors'],
            $result['fetched'],
            $result['inserted'],
            $result['http_requests'],
        ));

        return $result['status'] === 'success' ? self::SUCCESS : self::FAILURE;
    }
}
