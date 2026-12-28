<?php

declare(strict_types=1);

namespace App\Core;

/**
 * PDO connection factory and transaction helper.
 *
 * READ/WRITE SPLIT: read() and write() exist from day one and currently return
 * the same connection. When a read replica is added later, only this class
 * changes — no repository, service or controller is touched. Building the split
 * in now costs nothing; retrofitting it means auditing every query in the
 * application to decide which side it belongs on.
 */
final class Database
{
    private ?\PDO $writeConnection = null;
    private ?\PDO $readConnection  = null;
    private int $transactionDepth  = 0;

    public function __construct(private readonly array $config) {}

    public function write(): \PDO
    {
        return $this->writeConnection ??= $this->connect($this->config['write'] ?? $this->config);
    }

    public function read(): \PDO
    {
        if (empty($this->config['read'])) {
            return $this->write();
        }

        return $this->readConnection ??= $this->connect($this->config['read']);
    }

    /**
     * Run a callback inside a transaction, with SAVEPOINT support for nesting.
     *
     * Nesting matters here: admitting a student is a transaction, and it calls
     * a service that also wants one. Without savepoints, PDO throws on the
     * inner beginTransaction and the outer work is lost.
     */
    public function transaction(callable $callback): mixed
    {
        $this->begin();

        try {
            $result = $callback($this->write());
            $this->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    public function begin(): void
    {
        if ($this->transactionDepth === 0) {
            $this->write()->beginTransaction();
        } else {
            $this->write()->exec('SAVEPOINT sams_' . $this->transactionDepth);
        }

        $this->transactionDepth++;
    }

    public function commit(): void
    {
        if ($this->transactionDepth === 0) {
            return;
        }

        $this->transactionDepth--;

        if ($this->transactionDepth === 0) {
            $this->write()->commit();
        } else {
            $this->write()->exec('RELEASE SAVEPOINT sams_' . $this->transactionDepth);
        }
    }

    public function rollBack(): void
    {
        if ($this->transactionDepth === 0) {
            return;
        }

        $this->transactionDepth--;

        if ($this->transactionDepth === 0) {
            $this->write()->rollBack();
        } else {
            $this->write()->exec('ROLLBACK TO SAVEPOINT sams_' . $this->transactionDepth);
        }
    }

    public function inTransaction(): bool
    {
        return $this->transactionDepth > 0;
    }

    private function connect(array $config): \PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $config['host'] ?? '127.0.0.1',
            $config['port'] ?? '3306',
            $config['database'] ?? 'sams',
            $config['charset'] ?? 'utf8mb4'
        );

        $pdo = new \PDO($dsn, $config['username'] ?? '', $config['password'] ?? '', [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,

            // THE SINGLE MOST IMPORTANT LINE IN THIS FILE.
            // With emulation on, PDO interpolates parameters into the SQL string
            // itself, and a clever encoding can escape the quoting. With it off,
            // parameters travel to MySQL separately from the statement and can
            // never be parsed as SQL. This is what makes injection structurally
            // impossible rather than merely unlikely.
            \PDO::ATTR_EMULATE_PREPARES   => false,

            // Integers come back as int, not "42". Prevents subtle bugs where
            // a tenant_id compared with === silently fails against a string.
            \PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);

        // Strict mode: MySQL raises errors instead of silently truncating data.
        // A student name quietly cut to 80 characters is a data-integrity bug
        // nobody notices until a parent complains.
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        $pdo->exec("SET SESSION time_zone = '+00:00'");

        return $pdo;
    }
}
