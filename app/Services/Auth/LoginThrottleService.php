<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Core\Database;
use App\Exceptions\RateLimitException;

/**
 * Brute-force protection, on two axes at once.
 *
 * PER IDENTIFIER — stops an attacker grinding one account's password.
 * PER IP         — stops credential stuffing, where one address tries a
 *                  thousand different email addresses once each. An
 *                  identifier-only limit misses that entirely, because no
 *                  single account ever reaches its threshold.
 *
 * Counters live in the `rate_limits` table for v1. RateLimiterInterface means
 * moving to Redis later touches this class alone.
 */
final class LoginThrottleService
{
    private const IDENTIFIER_LIMIT  = 5;
    private const IDENTIFIER_WINDOW = 900;   // 15 minutes

    private const IP_LIMIT  = 20;
    private const IP_WINDOW = 900;

    public function __construct(private readonly Database $db) {}

    /** @throws RateLimitException */
    public function check(string $identifier, string $ip): void
    {
        $this->assertUnder('login:id:' . mb_strtolower($identifier), self::IDENTIFIER_LIMIT, self::IDENTIFIER_WINDOW);
        $this->assertUnder('login:ip:' . $ip, self::IP_LIMIT, self::IP_WINDOW);
    }

    public function recordFailure(string $identifier, string $ip): void
    {
        $this->hit('login:id:' . mb_strtolower($identifier), self::IDENTIFIER_WINDOW);
        $this->hit('login:ip:' . $ip, self::IP_WINDOW);
    }

    /**
     * Clear the identifier bucket after a successful login — but NOT the IP
     * bucket. An attacker who guesses one password out of many attempts should
     * not get their whole IP budget refunded for it.
     */
    public function recordSuccess(string $identifier): void
    {
        $this->db->write()
            ->prepare('DELETE FROM rate_limits WHERE bucket_key = :key')
            ->execute([':key' => 'login:id:' . mb_strtolower($identifier)]);
    }

    /** Remaining attempts, for the "3 attempts left" message. */
    public function remaining(string $identifier): int
    {
        return max(0, self::IDENTIFIER_LIMIT - $this->hits('login:id:' . mb_strtolower($identifier)));
    }

    private function assertUnder(string $key, int $limit, int $window): void
    {
        $hits = $this->hits($key);

        if ($hits >= $limit) {
            throw (new RateLimitException(
                'Too many attempts. Please wait a few minutes before trying again.'
            ))->withContext(['bucket' => $key, 'retry_after' => $window]);
        }
    }

    private function hits(string $key): int
    {
        $stmt = $this->db->read()->prepare(
            'SELECT COALESCE(SUM(hits), 0) FROM rate_limits
              WHERE bucket_key = :key AND expires_at > NOW()'
        );
        $stmt->execute([':key' => $key]);

        return (int) $stmt->fetchColumn();
    }

    private function hit(string $key, int $window): void
    {
        // ON DUPLICATE KEY against (bucket_key, window_start) so two concurrent
        // failed logins increment rather than racing to insert.
        $stmt = $this->db->write()->prepare(
            'INSERT INTO rate_limits (bucket_key, hits, window_start, expires_at)
             VALUES (:key, 1, :start, :expires)
             ON DUPLICATE KEY UPDATE hits = hits + 1'
        );

        $windowStart = date('Y-m-d H:i:s', (int) (floor(time() / $window) * $window));

        $stmt->execute([
            ':key'     => $key,
            ':start'   => $windowStart,
            ':expires' => date('Y-m-d H:i:s', time() + $window),
        ]);
    }

    /** Called by cron. */
    public function prune(): int
    {
        return (int) $this->db->write()->exec('DELETE FROM rate_limits WHERE expires_at < NOW()');
    }
}
