<?php

declare(strict_types=1);

namespace Meteo\Database;

/**
 * Applies versioned SQL migrations from database/migrations in order.
 *
 * - Each file runs in its own transaction.
 * - A PostgreSQL advisory lock prevents concurrent runs (e.g. several
 *   containers starting at once).
 * - Checksums detect edits to already-applied migrations.
 * - After migrating, runtime privileges are granted to the runtime user
 *   when it differs from the migration user.
 */
final class Migrator
{
    public const int LOCK_KEY = 74_210_001;

    public function __construct(
        private readonly Database $db,
        private readonly string $directory,
    ) {
    }

    /**
     * @return list<string> Versions applied in this run.
     */
    public function migrate(?string $runtimeUser = null, int $lockWaitSeconds = 60): array
    {
        $this->acquireLock($lockWaitSeconds);

        try {
            $this->ensureMigrationsTable();
            $applied = $this->appliedChecksums();
            $done = [];

            foreach ($this->files() as $version => $path) {
                $sql = (string) file_get_contents($path);
                $checksum = hash('sha256', $sql);

                if (isset($applied[$version])) {
                    if ($applied[$version] !== $checksum) {
                        throw new DatabaseException(sprintf(
                            'Migration %s was modified after being applied. Create a new migration instead.',
                            $version,
                        ));
                    }
                    continue;
                }

                $this->db->transaction(function (Database $db) use ($sql, $version, $checksum): void {
                    $db->pdo()->exec($sql);
                    $db->run(
                        'INSERT INTO schema_migrations (version, checksum) VALUES (:v, :c)',
                        ['v' => $version, 'c' => $checksum],
                    );
                });
                $done[] = $version;
            }

            if ($runtimeUser !== null && $runtimeUser !== '' && $runtimeUser !== $this->currentUser()) {
                $this->grantRuntimePrivileges($runtimeUser);
            }

            return $done;
        } finally {
            $this->db->releaseLock(self::LOCK_KEY);
        }
    }

    /** @return array<string, array{applied: bool, applied_at: ?string}> */
    public function status(): array
    {
        // Read-only: works with the runtime user, which cannot create tables.
        $exists = $this->db->fetchValue("SELECT to_regclass('public.schema_migrations') IS NOT NULL");
        $rows = $exists ? $this->db->fetchAll('SELECT version, applied_at FROM schema_migrations') : [];
        $applied = array_column($rows, 'applied_at', 'version');

        $status = [];
        foreach (array_keys($this->files()) as $version) {
            $status[$version] = [
                'applied' => isset($applied[$version]),
                'applied_at' => isset($applied[$version]) ? (string) $applied[$version] : null,
            ];
        }

        return $status;
    }

    /** @return array<string, string> version => path, sorted */
    public function files(): array
    {
        $files = [];
        foreach (glob($this->directory . '/*.sql') ?: [] as $path) {
            $files[basename($path, '.sql')] = $path;
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    private function acquireLock(int $waitSeconds): void
    {
        $deadline = time() + $waitSeconds;
        while (!$this->db->tryLock(self::LOCK_KEY)) {
            if (time() >= $deadline) {
                throw new DatabaseException('Another migration is running (advisory lock held).');
            }
            sleep(1);
        }
    }

    private function ensureMigrationsTable(): void
    {
        $this->db->pdo()->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version    text PRIMARY KEY,
                checksum   text NOT NULL,
                applied_at timestamptz NOT NULL DEFAULT now()
            )',
        );
    }

    /** @return array<string, string> */
    private function appliedChecksums(): array
    {
        $rows = $this->db->fetchAll('SELECT version, checksum FROM schema_migrations');

        return array_column($rows, 'checksum', 'version');
    }

    private function currentUser(): string
    {
        return (string) $this->db->fetchValue('SELECT current_user');
    }

    private function grantRuntimePrivileges(string $user): void
    {
        $exists = $this->db->fetchValue('SELECT 1 FROM pg_roles WHERE rolname = :r', ['r' => $user]);
        if (!$exists) {
            return;
        }

        $role = '"' . str_replace('"', '""', $user) . '"';
        $pdo = $this->db->pdo();
        $pdo->exec("GRANT USAGE ON SCHEMA public TO {$role}");
        $pdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        $pdo->exec("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO {$role}");
        // The runtime user must not alter migration bookkeeping.
        $pdo->exec("REVOKE INSERT, UPDATE, DELETE ON schema_migrations FROM {$role}");
    }
}
