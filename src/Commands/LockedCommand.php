<?php

declare(strict_types=1);

namespace Meteo\Commands;

use Meteo\Services\SyncLock;

/**
 * Base for commands that must not overlap (sync, import, backfill,
 * aggregate, demo seeding). They share one lock per database.
 */
abstract class LockedCommand extends Command
{
    protected function handle(): int
    {
        $lock = new SyncLock($this->app->db(), $this->app->config()->string('cache.path') . '/locks');
        if (!$lock->acquire()) {
            $this->warn('Another synchronisation process is running; exiting.');

            return self::LOCKED;
        }

        try {
            return $this->handleLocked();
        } finally {
            $lock->release();
        }
    }

    abstract protected function handleLocked(): int;
}
