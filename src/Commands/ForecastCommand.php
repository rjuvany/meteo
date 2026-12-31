<?php

declare(strict_types=1);

namespace Meteo\Commands;

use Meteo\Weather\OpenMeteo\OpenMeteoException;

/**
 * Not a LockedCommand: it writes only its own table, in one idempotent
 * transaction, and must not be skipped while a sync holds the shared lock.
 */
final class ForecastCommand extends Command
{
    public static function name(): string
    {
        return 'weather:forecast';
    }

    public static function description(): string
    {
        return 'Fetch the daily forecast from Open-Meteo (run hourly)';
    }

    public static function options(): array
    {
        return ['quiet' => 'Print nothing on success'];
    }

    protected function handle(): int
    {
        $config = $this->app->config();
        if (!$config->forecastEnabled()) {
            if (!$this->flag('quiet')) {
                $this->line($config->isDemo() ? 'The forecast is not used in demo mode.' : 'The forecast is disabled (FORECAST_ENABLED=false).');
            }

            return self::SUCCESS;
        }

        try {
            $days = $this->app->forecast()->refresh();
        } catch (OpenMeteoException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (!$this->flag('quiet')) {
            $this->info(sprintf('Forecast stored: %d days', $days));
        }

        return self::SUCCESS;
    }
}
