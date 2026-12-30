<?php

declare(strict_types=1);

namespace Meteo\Services;

use Meteo\Database\Database;

/**
 * Prevents overlapping synchronisation processes.
 *
 * Primary: PostgreSQL session advisory lock (works across hosts and
 * containers sharing the database). Secondary: a local flock() so two
 * processes on the same host never even open competing API sessions.
 */
final class SyncLock
{
    public const int BASE_KEY = 74_210_100;

    /** @var resource|null */
    private $handle = null;
    private bool $dbLocked = false;

    public function __construct(
        private readonly Database $db,
        private readonly string $lockDirectory,
        private readonly int $key = self::BASE_KEY,
    ) {
    }

    public function acquire(): bool
    {
        if (!is_dir($this->lockDirectory)) {
            @mkdir($this->lockDirectory, 0775, true);
        }
        $handle = @fopen($this->lockDirectory . '/sync-' . $this->key . '.lock', 'c');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open the lock file in ' . $this->lockDirectory);
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }
        $this->handle = $handle;

        if (!$this->db->tryLock($this->key)) {
            $this->releaseFile();

            return false;
        }
        $this->dbLocked = true;

        return true;
    }

    public function release(): void
    {
        if ($this->dbLocked) {
            try {
                $this->db->releaseLock($this->key);
            } catch (\Throwable) {
                // Session locks are released on disconnect anyway.
            }
            $this->dbLocked = false;
        }
        $this->releaseFile();
    }

    public function __destruct()
    {
        $this->release();
    }

    private function releaseFile(): void
    {
        if (is_resource($this->handle)) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
        }
        $this->handle = null;
    }
}
