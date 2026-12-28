<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/Support/Uid.php';

use App\Support\Uid;

/**
 * Base class for all seeders.
 *
 * EVERY SEEDER MUST BE IDEMPOTENT — running it twice produces the same result
 * as running it once. Seeders get re-run: after adding a permission, after a
 * failed deploy, by a nervous developer at 2am. A seeder that duplicates rows
 * on the second run is worse than no seeder.
 *
 * The pattern used throughout is INSERT ... ON DUPLICATE KEY UPDATE against a
 * real unique constraint, so idempotency is enforced by the database rather
 * than by a SELECT-then-INSERT check that races.
 */
abstract class Seeder
{
    public function __construct(protected PDO $db) {}

    abstract public function run(): void;

    /** Human-readable name for CLI output. */
    public function name(): string
    {
        return static::class;
    }

    protected function uid(): string
    {
        return Uid::generate();
    }

    protected function say(string $message, string $style = 'dim'): void
    {
        sams_out('    ' . $message, $style);
    }

    /**
     * Hash a password with the strongest algorithm this PHP build supports.
     *
     * Argon2id is preferred (memory-hard, resistant to GPU cracking). Some
     * shared hosts build PHP without it, so bcrypt cost 12 is the fallback —
     * detected at runtime rather than assumed, because guessing wrong here
     * means either a fatal error or silently weaker hashing.
     */
    protected function hashPassword(string $plain): string
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_hash($plain, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536,
                'time_cost'   => 4,
                'threads'     => 2,
            ]);
        }

        return password_hash($plain, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    /** Fetch a single scalar, or null. */
    protected function scalar(string $sql, array $params = []): mixed
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();

        return $value === false ? null : $value;
    }

    protected function rows(string $sql, array $params = []): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    protected function exec(string $sql, array $params = []): int
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount();
    }
}
