<?php

declare(strict_types=1);

namespace Meteo\Commands;

use Meteo\Database\Migrator;

final class StatusCommand extends Command
{
    public static function name(): string
    {
        return 'weather:status';
    }

    public static function description(): string
    {
        return 'Show configuration, database, data freshness and recent synchronisation runs';
    }

    protected function handle(): int
    {
        $config = $this->app->config();
        $this->line('Estació Meteo — status');
        $this->line(sprintf('  Mode:          %s', $config->isDemo() ? 'DEMO (synthetic data)' : 'production'));
        $this->line(sprintf('  Environment:   %s (debug %s)', $config->string('app.env'), $config->isDebug() ? 'on' : 'off'));
        $this->line(sprintf('  Station:       %s — %s', $config->string('station.name'), $config->string('station.location')));
        $this->line(sprintf('  Coordinates:   %.4f, %.4f (%s m)', $config->float('station.latitude'), $config->float('station.longitude'), $config->float('station.altitude')));
        $missing = $config->missingEcowittSettings();
        $this->line('  Ecowitt:       ' . ($missing === [] ? 'configured' : 'missing ' . implode(', ', $missing)));

        try {
            $db = $this->app->db();
            $version = (string) $db->fetchValue('SHOW server_version');
            $this->line('  PostgreSQL:    ' . $version);
        } catch (\Throwable $e) {
            $this->error('  PostgreSQL:    ' . $e->getMessage());

            return self::FAILURE;
        }

        $pending = 0;
        try {
            $migrator = new Migrator($this->app->db(), $config->string('base_path') . '/database/migrations');
            $pending = count(array_filter($migrator->status(), static fn (array $s): bool => !$s['applied']));
        } catch (\Throwable) {
            $pending = -1;
        }
        $this->line('  Migrations:    ' . match (true) {
            $pending === 0 => 'up to date',
            $pending > 0 => "{$pending} pending (run: php bin/console migrate)",
            default => 'unknown (insufficient privileges?)',
        });
        if ($pending !== 0) {
            return self::FAILURE;
        }

        $station = $this->app->stationContext()->station();
        if ($station === null) {
            $this->warn('  No station row yet: run "php bin/console weather:sync" (or weather:demo-seed in demo mode).');

            return self::SUCCESS;
        }

        $id = (int) $station['id'];
        $latest = $this->app->measurements()->latestTime($id);
        $count = $this->app->measurements()->count($id);
        $age = $latest ? time() - $latest->getTimestamp() : null;
        $stale = $age === null || $age > $config->int('weather.stale_threshold');

        $this->line(sprintf('  Measurements:  %d stored', $count));
        $this->line(sprintf(
            '  Latest:        %s%s',
            $latest ? $latest->setTimezone($config->timezone())->format('Y-m-d H:i:s') : '—',
            $age !== null ? sprintf(' (%s ago%s)', self::duration($age), $stale ? ', STALE' : '') : '',
        ));

        $forecastAt = $config->forecastEnabled() ? $this->app->forecasts()->fetchedAt($id) : null;
        $this->line('  Forecast:      ' . match (true) {
            !$config->forecastEnabled() => 'disabled',
            $forecastAt === null => 'none yet (run: php bin/console weather:forecast)',
            default => sprintf('%s (%s ago)', $forecastAt->setTimezone($config->timezone())->format('Y-m-d H:i:s'), self::duration(time() - $forecastAt->getTimestamp())),
        });

        $this->line();
        $this->line('Recent runs:');
        $rows = [];
        foreach ($this->app->syncLogs()->recent(10) as $log) {
            $rows[] = [
                $this->localTime((string) $log['started_at']),
                (string) $log['command'],
                (string) $log['status'],
                (string) $log['records_fetched'],
                (string) $log['records_inserted'],
                mb_strimwidth((string) ($log['error_message'] ?? ''), 0, 60, '…'),
            ];
        }
        $rows === [] ? $this->line('  (none)') : $this->table(['Started', 'Command', 'Status', 'Fetched', 'New', 'Error'], $rows);

        return $stale ? self::FAILURE : self::SUCCESS;
    }

    private static function duration(int $seconds): string
    {
        return match (true) {
            $seconds < 120 => $seconds . ' s',
            $seconds < 7200 => round($seconds / 60) . ' min',
            $seconds < 172800 => round($seconds / 3600, 1) . ' h',
            default => round($seconds / 86400, 1) . ' days',
        };
    }
}
