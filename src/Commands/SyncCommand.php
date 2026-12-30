<?php

declare(strict_types=1);

namespace Meteo\Commands;

final class SyncCommand extends LockedCommand
{
    public static function name(): string
    {
        return 'weather:sync';
    }

    public static function description(): string
    {
        return 'Fetch the latest measurements and store them (run every WEATHER_SYNC_INTERVAL seconds)';
    }

    public static function options(): array
    {
        return ['quiet' => 'Print nothing on success'];
    }

    protected function handleLocked(): int
    {
        $result = $this->app->sync()->syncLatest();

        if (!$this->flag('quiet')) {
            $last = $result['last'] ?? null;
            $this->info(sprintf(
                'Sync %s: %d fetched, %d new, %d skipped%s',
                $result['status'],
                $result['fetched'],
                $result['inserted'],
                $result['skipped'],
                $last ? ' — measured at ' . $last->setTimezone($this->app->config()->timezone())->format('Y-m-d H:i:s') : '',
            ));
            foreach ($result['warnings'] ?? [] as $warning) {
                $this->warn('  ' . $warning);
            }
        }

        return self::SUCCESS;
    }
}
