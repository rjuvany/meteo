<?php

declare(strict_types=1);

namespace Meteo\Database;

use PDO;
use PDOStatement;

/**
 * Thin, lazily-connected PDO wrapper. All queries are parameterised.
 */
final class Database
{
    private ?PDO $pdo = null;

    /** @param \Closure(): PDO $connector */
    public function __construct(private readonly \Closure $connector)
    {
    }

    public static function fromPdo(PDO $pdo): self
    {
        $db = new self(static fn (): PDO => $pdo);
        $db->pdo = $pdo;

        return $db;
    }

    public function pdo(): PDO
    {
        return $this->pdo ??= ($this->connector)();
    }

    public function isConnected(): bool
    {
        return $this->pdo !== null;
    }

    /** @param array<string|int, mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $name = is_int($key) ? $key + 1 : (str_starts_with($key, ':') ? $key : ':' . $key);
            $statement->bindValue($name, $value, match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            });
        }
        $statement->execute();

        return $statement;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string|int, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string|int, mixed> $params */
    public function fetchValue(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * @template T
     * @param callable(self): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            return $callback($this);
        }

        $pdo->beginTransaction();
        try {
            $result = $callback($this);
            $pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Session-level advisory lock; released by releaseLock() or on disconnect.
     */
    public function tryLock(int $key): bool
    {
        return (bool) $this->fetchValue('SELECT pg_try_advisory_lock(:key)', ['key' => $key]);
    }

    public function releaseLock(int $key): void
    {
        $this->run('SELECT pg_advisory_unlock(:key)', ['key' => $key]);
    }

    /**
     * Stream rows with a server-side cursor so large result sets never sit in
     * PHP memory. Runs inside its own transaction (required for cursors).
     *
     * @param array<string|int, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function cursor(string $sql, array $params = [], int $batch = 2000): \Generator
    {
        $pdo = $this->pdo();
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        $name = 'meteo_cursor_' . bin2hex(random_bytes(4));

        try {
            $this->run("DECLARE {$name} NO SCROLL CURSOR FOR {$sql}", $params);
            while (true) {
                $rows = $pdo->query("FETCH {$batch} FROM {$name}")->fetchAll(PDO::FETCH_ASSOC);
                if ($rows === []) {
                    break;
                }
                foreach ($rows as $row) {
                    yield $row;
                }
            }
            $pdo->exec("CLOSE {$name}");
        } finally {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->commit();
            }
        }
    }
}
