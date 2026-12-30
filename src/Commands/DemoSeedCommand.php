<?php

declare(strict_types=1);

namespace Meteo\Commands;

final class DemoSeedCommand extends LockedCommand
{
    public static function name(): string
    {
        return 'weather:demo-seed';
    }

    public static function description(): string
    {
        return 'Generate synthetic history for the isolated demo station (DEMO_MODE only)';
    }

    public static function options(): array
    {
        return ['months=N' => 'Months of history to generate (default 13, min 1, max 36)'];
    }

    protected function handleLocked(): int
    {
        if (!$this->app->config()->isDemo()) {
            $this->error('Refusing to seed: set DEMO_MODE=true (demo data is kept on a separate station).');

            return self::FAILURE;
        }

        $months = $this->intOption('months', 13, 1, 36);
        $started = microtime(true);
        $result = $this->app->sync()->seedDemo($months, fn (string $m) => $this->line('  ' . $m));
        $this->app->cache()->clear();
        $this->info(sprintf(
            'Demo data ready: %d measurements, %d daily summaries (%.1f s).',
            $result['inserted'],
            $result['days'],
            microtime(true) - $started,
        ));

        return self::SUCCESS;
    }
}
