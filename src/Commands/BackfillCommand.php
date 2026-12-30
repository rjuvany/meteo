<?php

declare(strict_types=1);

namespace Meteo\Commands;

final class BackfillCommand extends LockedCommand
{
    public static function name(): string
    {
        return 'weather:backfill';
    }

    public static function description(): string
    {
        return 'Detect gaps in recent data and recover them from the Ecowitt history API';
    }

    public static function options(): array
    {
        return ['days=N' => 'Look back N days (default 7, max 365)'];
    }

    protected function handleLocked(): int
    {
        if ($this->app->config()->isDemo()) {
            $this->info('DEMO_MODE is enabled: demo data has no recoverable gaps.');

            return self::SUCCESS;
        }

        $days = $this->intOption('days', 7, 1, 365);
        $result = $this->app->sync()->backfill($days, fn (string $m) => $this->line('  ' . $m));
        $this->info(sprintf(
            'Backfill %s: %d gaps, %d records, %d new, %d errors',
            $result['status'],
            $result['gaps'],
            $result['fetched'],
            $result['inserted'],
            $result['errors'],
        ));

        return $result['status'] === 'success' ? self::SUCCESS : self::FAILURE;
    }
}
