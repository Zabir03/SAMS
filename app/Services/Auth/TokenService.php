<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Contracts\TokenSignerInterface;
use App\Core\Database;
use App\Core\Env;
use App\Core\Logger;
use App\Exceptions\AuthenticationException;
use App\Support\Uid;

/**
 * Issues, verifies, rotates and revokes tokens.
 *
 * ACCESS TOKEN  — a short-lived (15 min) JWT. Stateless: verifying it needs no
 *                 database round trip beyond the user lookup that authorization
 *                 requires anyway.
 * REFRESH TOKEN — a 64-byte opaque random string, NOT a JWT. Only its SHA-256
 *                 hash is stored, so a database dump does not yield usable
 *                 sessions. Rotated on every use, with reuse detection.
 *
 * WHAT IS DELIBERATELY ABSENT FROM THE ACCESS TOKEN: email, name, phone, school
 * name, and — most importantly — the permission list. A JWT is not an
 * authorization cache. Permissions are loaded server-side on every request, so
 * revoking a permission takes effect immediately rather than whenever the
 * user's token happens to expire.
 */
final class TokenService
{
    private TokenSignerInterface $signer;

    public function __construct(
        private readonly Database $db,
        private readonly Logger $logger,
        ?TokenSignerInterface $signer = null,
    ) {
        // Prefer the audited library when it is installed; fall back to the
        // built-in signer so the application still works without Composer.
        $this->signer = $signer ?? (FirebaseTokenSigner::isAvailable()
            ? new FirebaseTokenSigner()
            : new HmacTokenSigner());
    }

    public function signerName(): string
    {
        return $this->signer->name();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Access tokens
    // ─────────────────────────────────────────────────────────────────────

    /**
     * @param array{id:int,uid:string,tenant_id:?int,token_version:int} $user
     * @param string $roleSlug
     */
    public function issueAccessToken(array $user, string $roleSlug, ?int $impersonatorId = null): array
    {
        $now = time();
        $ttl = (int) Env::get('JWT_ACCESS_TTL', 900);
        $jti = Uid::generate();

        $claims = [
            'iss' => (string) Env::get('JWT_ISSUER', (string) Env::get('APP_URL', 'sams')),
            'aud' => (string) Env::get('JWT_AUDIENCE', 'sams-api'),
            'sub' => $user['uid'],                       // public uid, never the DB id
            'tid' => $user['tenant_id'],                 // CROSS-CHECK ONLY — see verifyAccessToken()
            'rol' => $roleSlug,
            'typ' => 'access',
            'jti' => $jti,
            'ver' => (int) $user['token_version'],
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $ttl,
        ];

        if ($impersonatorId !== null) {
            $claims['act'] = $impersonatorId;   // actor, for support impersonation
        }

        return [
            'token'      => $this->signer->sign($claims, $this->currentSecret()),
            'expires_in' => $ttl,
            'jti'        => $jti,
        ];
    }

    /**
     * Verify an access token and return its claims.
     *
     * Signature and expiry only. The caller (AuthenticateMiddleware) is
     * responsible for the checks that need the database — token_version, the
     * jti denylist, and the tid cross-check — because those belong with the
     * user row lookup rather than duplicated here.
     */
    public function verifyAccessToken(string $token): array
    {
        $claims = $this->signer->verify($token, $this->secrets());

        if (($claims['typ'] ?? null) !== 'access') {
            // Stops a refresh token — or any other token type added later —
            // being presented as an access token.
            throw new AuthenticationException('Wrong token type.');
        }

        $expectedIssuer   = (string) Env::get('JWT_ISSUER', (string) Env::get('APP_URL', 'sams'));
        $expectedAudience = (string) Env::get('JWT_AUDIENCE', 'sams-api');

        // Without these, a token issued by a DIFFERENT deployment sharing the
        // same secret (staging, a sister product) would be accepted here.
        if (($claims['iss'] ?? null) !== $expectedIssuer) {
            throw new AuthenticationException('Token issuer mismatch.');
        }

        if (($claims['aud'] ?? null) !== $expectedAudience) {
            throw new AuthenticationException('Token audience mismatch.');
        }

        return $claims;
    }

    /** Has this specific token been individually revoked? */
    public function isRevoked(string $jti): bool
    {
        $stmt = $this->db->read()->prepare(
            'SELECT 1 FROM revoked_tokens WHERE jti = :jti AND expires_at > NOW() LIMIT 1'
        );
        $stmt->execute([':jti' => $jti]);

        return $stmt->fetchColumn() !== false;
    }

    public function revokeAccessToken(string $jti, int $userId, ?int $tenantId, int $expiresAt, string $reason): void
    {
        $stmt = $this->db->write()->prepare(
            'INSERT IGNORE INTO revoked_tokens (jti, user_id, tenant_id, reason, expires_at)
             VALUES (:jti, :user_id, :tenant_id, :reason, :expires_at)'
        );

        $stmt->execute([
            ':jti'        => $jti,
            ':user_id'    => $userId,
            ':tenant_id'  => $tenantId,
            ':reason'     => $reason,
            ':expires_at' => date('Y-m-d H:i:s', $expiresAt),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Refresh tokens
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Issue a refresh token.
     *
     * The raw value is returned to the caller ONCE and never stored. What goes
     * in the database is its SHA-256 hash, so an attacker with a copy of the
     * database still cannot mint a session.
     */
    public function issueRefreshToken(array $user, ?string $familyId = null,
                                      array $device = []): array
    {
        $raw    = bin2hex(random_bytes(32));          // CSPRNG, 64 hex characters
        $family = $familyId ?? Uid::generate();
        $ttl    = (int) Env::get('JWT_REFRESH_TTL', 2592000);

        $stmt = $this->db->write()->prepare(
            'INSERT INTO refresh_tokens
                (tenant_id, user_id, family_id, token_hash, device_label, device_hash,
                 ip_address, user_agent, expires_at)
             VALUES (:tenant_id, :user_id, :family_id, :hash, :device_label, :device_hash,
                     INET6_ATON(:ip), :user_agent, :expires_at)'
        );

        $stmt->execute([
            ':tenant_id'    => $user['tenant_id'],
            ':user_id'      => $user['id'],
            ':family_id'    => $family,
            ':hash'         => hash('sha256', $raw),
            ':device_label' => $device['label'] ?? null,
            ':device_hash'  => isset($device['user_agent']) ? hash('sha256', $device['user_agent']) : null,
            ':ip'           => $device['ip'] ?? '0.0.0.0',
            ':user_agent'   => substr((string) ($device['user_agent'] ?? ''), 0, 255),
            ':expires_at'   => date('Y-m-d H:i:s', time() + $ttl),
        ]);

        return [
            'token'      => $raw,
            'family_id'  => $family,
            'id'         => (int) $this->db->write()->lastInsertId(),
            'expires_in' => $ttl,
        ];
    }

    /**
     * Exchange a refresh token for a new pair, with REUSE DETECTION.
     *
     * The attack this defends against: an attacker steals a refresh token. Both
     * they and the legitimate user now hold the same token. Whoever uses it
     * second presents a token that has already been rotated away.
     *
     * Rather than simply rejecting that second use, we revoke the ENTIRE FAMILY
     * — every descendant token in the rotation chain. Both parties are logged
     * out, and the real user's next login re-establishes a clean family. A
     * stolen token therefore buys an attacker one refresh at most, and it makes
     * the theft visible in the audit log instead of silent.
     *
     * The exchange callback issues and links the replacement while the
     * original token remains locked.
     */
    public function rotateRefreshToken(string $rawToken, callable $exchange): array
    {
        // Commit reuse revocation before reporting the failure. The row lock
        // remains held through replacement issuance and markRotated().
        $result = $this->db->transaction(function (\PDO $pdo) use ($rawToken, $exchange): ?array {
            $hash = hash('sha256', $rawToken);
            $stmt = $pdo->prepare(
                'SELECT id, user_id, tenant_id, family_id, expires_at, revoked_at, revoked_reason
                   FROM refresh_tokens WHERE token_hash = :hash LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([':hash' => $hash]);
            $row = $stmt->fetch();

            if ($row === false) {
                throw new AuthenticationException('Invalid refresh token.');
            }

            if ($row['revoked_at'] !== null) {
                if ($row['revoked_reason'] !== 'rotated') {
                    return null;
                }
                $this->revokeFamily((string) $row['family_id'], 'reuse_detected');
                $pdo->prepare("UPDATE refresh_tokens SET revoked_reason = 'reuse_detected' WHERE id = :id")
                    ->execute([':id' => $row['id']]);
                // Invalidate access tokens already issued to this user.
                $pdo->prepare('UPDATE users SET token_version = token_version + 1 WHERE id = :id')
                    ->execute([':id' => $row['user_id']]);
                $this->logger->critical('Refresh token reuse detected', [
                    'user_id' => $row['user_id'], 'family_id' => $row['family_id'],
                ]);

                return null;
            }

            if (strtotime((string) $row['expires_at']) <= time()) {
                throw new AuthenticationException('Refresh token has expired.');
            }

            return $exchange([
                'id' => (int) $row['id'],
                'user_id' => (int) $row['user_id'],
                'tenant_id' => $row['tenant_id'] === null ? null : (int) $row['tenant_id'],
                'family_id' => (string) $row['family_id'],
            ]);
        });

        if ($result === null) {
            throw new AuthenticationException('This session has ended. Please sign in again.');
        }

        return $result;
    }

    /** Mark a token as rotated and link it to its replacement. */
    public function markRotated(int $tokenId, int $replacementId): void
    {
        $stmt = $this->db->write()->prepare(
            "UPDATE refresh_tokens
                SET revoked_at = NOW(), revoked_reason = 'rotated',
                    replaced_by = :replacement, last_used_at = NOW()
              WHERE id = :id"
        );

        $stmt->execute([':replacement' => $replacementId, ':id' => $tokenId]);
    }

    public function revokeRefreshToken(string $rawToken, string $reason = 'logout'): bool
    {
        $stmt = $this->db->write()->prepare(
            'UPDATE refresh_tokens
                SET revoked_at = NOW(), revoked_reason = :reason
              WHERE token_hash = :hash AND revoked_at IS NULL'
        );

        $stmt->execute([':reason' => $reason, ':hash' => hash('sha256', $rawToken)]);

        return $stmt->rowCount() > 0;
    }

    public function revokeFamily(string $familyId, string $reason): int
    {
        $stmt = $this->db->write()->prepare(
            'UPDATE refresh_tokens
                SET revoked_at = NOW(), revoked_reason = :reason
              WHERE family_id = :family AND revoked_at IS NULL'
        );

        $stmt->execute([':reason' => $reason, ':family' => $familyId]);

        return $stmt->rowCount();
    }

    /**
     * End every session for a user.
     *
     * Bumping token_version is what makes this immediate: every access token
     * ever issued to this user carries the old `ver` and is rejected on its
     * next use, without needing a denylist entry per token.
     */
    public function revokeAllForUser(int $userId, string $reason = 'logout_all'): void
    {
        $this->db->transaction(function (\PDO $pdo) use ($userId, $reason): void {
            $pdo->prepare(
                'UPDATE refresh_tokens SET revoked_at = NOW(), revoked_reason = :reason
                  WHERE user_id = :user_id AND revoked_at IS NULL'
            )->execute([':reason' => $reason, ':user_id' => $userId]);

            $pdo->prepare('UPDATE users SET token_version = token_version + 1 WHERE id = :user_id')
                ->execute([':user_id' => $userId]);
        });
    }

    /** Delete expired rows. Called by cron, not on the request path. */
    public function pruneExpired(): int
    {
        $removed  = $this->db->write()->exec('DELETE FROM refresh_tokens WHERE expires_at < NOW()');
        $removed += $this->db->write()->exec('DELETE FROM revoked_tokens WHERE expires_at < NOW()');

        return (int) $removed;
    }

    // ─────────────────────────────────────────────────────────────────────

    private function currentSecret(): string
    {
        $secret = (string) Env::get('JWT_SECRET', '');

        if ($secret === '') {
            throw new \LogicException('JWT_SECRET is not set. The application cannot issue tokens.');
        }

        return $secret;
    }

    /**
     * Current secret plus the previous one, if a rotation is in progress.
     *
     * Rotating the JWT secret would otherwise log every user out at once.
     * Accepting the previous secret for a short window makes rotation a
     * non-event; drop JWT_SECRET_PREVIOUS after the access-token TTL has passed.
     *
     * @return string[]
     */
    private function secrets(): array
    {
        return array_values(array_filter([
            (string) Env::get('JWT_SECRET', ''),
            (string) Env::get('JWT_SECRET_PREVIOUS', ''),
        ]));
    }
}
