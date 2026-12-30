<?php

declare(strict_types=1);

namespace Meteo\Database;

use Meteo\Support\Config;
use PDO;

final class ConnectionFactory
{
    public function __construct(private readonly Config $config)
    {
    }

    /** Runtime connection with least-privilege credentials. */
    public function runtime(): Database
    {
        return new Database(fn (): PDO => $this->connect(
            $this->config->string('db.username'),
            $this->config->string('db.password'),
        ));
    }

    /** Privileged connection used only for schema migrations. */
    public function migration(): Database
    {
        return new Database(fn (): PDO => $this->connect(
            $this->config->string('db.migration_username'),
            $this->config->string('db.migration_password'),
        ));
    }

    private function connect(string $username, string $password): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s;application_name=estacio-meteo',
            $this->config->string('db.host'),
            $this->config->int('db.port'),
            $this->config->string('db.database'),
            $this->config->string('db.sslmode'),
        );

        try {
            $pdo = new PDO($dsn, $username, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
                PDO::ATTR_TIMEOUT => 5,
            ]);
        } catch (\PDOException $e) {
            // Re-throw without the DSN/credentials that PDO may include.
            throw new DatabaseException('Could not connect to the database: ' . self::safeMessage($e), 0, $e);
        }

        // All timestamps are exchanged in UTC; local-time logic is explicit in SQL.
        $pdo->exec("SET TIME ZONE 'UTC'");
        $pdo->exec("SET statement_timeout = '30s'");

        return $pdo;
    }

    private static function safeMessage(\PDOException $e): string
    {
        $message = $e->getMessage();
        $message = (string) preg_replace('/password=[^\s;]+/i', 'password=[REDACTED]', $message);

        return (string) preg_replace('/(user|role) "[^"]*"/i', '$1 "[REDACTED]"', $message);
    }
}
