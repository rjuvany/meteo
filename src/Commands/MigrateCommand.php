<?php

declare(strict_types=1);

namespace Meteo\Commands;

use Meteo\Database\Migrator;

final class MigrateCommand extends Command
{
    public static function name(): string
    {
        return 'migrate';
    }

    public static function description(): string
    {
        return 'Apply pending database migrations (uses DB_MIGRATION_* credentials)';
    }

    public static function options(): array
    {
        return [
            'status' => 'Show migration status without applying anything',
            'wait=SECONDS' => 'Seconds to wait for a concurrent migration lock (default 60)',
        ];
    }

    protected function handle(): int
    {
        $config = $this->app->config();
        $migrator = new Migrator($this->app->migrationDb(), $config->string('base_path') . '/database/migrations');

        if ($this->flag('status')) {
            $rows = [];
            foreach ($migrator->status() as $version => $state) {
                $rows[] = [$version, $state['applied'] ? 'applied' : 'pending', $this->localTime($state['applied_at'])];
            }
            $this->table(['Migration', 'Status', 'Applied at'], $rows);

            return self::SUCCESS;
        }

        $applied = $migrator->migrate($config->string('db.username'), $this->intOption('wait', 60, 0, 3600));
        if ($applied === []) {
            $this->info('Database schema is up to date.');
        } else {
            foreach ($applied as $version) {
                $this->info('Applied ' . $version);
            }
        }

        return self::SUCCESS;
    }
}
