<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * THE ONE REPOSITORY THAT IS NOT TENANT SCOPED — AND WHY THAT IS CORRECT.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Every other repository extends BaseRepository and cannot express a query
 * without tenant_id. This one deliberately does not, because of a genuine
 * chicken-and-egg problem:
 *
 *     To scope a query by tenant, you need TenantContext.
 *     To build TenantContext, you need the authenticated user.
 *     To authenticate the user, you must first FIND them by email.
 *     At that moment, no tenant is known yet.
 *
 * It is therefore separated into its own class rather than hidden as a method
 * on a scoped repository, so that "which code can read across tenants?" has a
 * short, greppable answer: this file and the Platform repositories.
 *
 * THE GUARD RAILS THAT REPLACE TENANT SCOPING HERE:
 *   1. Every method is read-only except the narrow login-state updates.
 *   2. Methods return only what authentication needs — never a list, never a
 *      search, never anything a caller could iterate to enumerate a school.
 *   3. findForLogin() returns at most ONE row.
 *   4. Nothing here is reachable from a controller. Only AuthService and the
 *      authentication middleware use it.
 *
 * If a future method here ever returns more than one row, that is the moment to
 * stop and reconsider.
 */
final class AuthUserRepository
{
    public function __construct(private readonly Database $db) {}

    /**
     * Find a user by email or username for the login attempt.
     *
     * On duplicate emails across tenants: the schema's unique key is
     * (tenant_id, email), so the same address CAN exist at two schools — a
     * parent with children at both, for instance. This returns the oldest
     * active match, and a school-selection step at login is the correct fix
     * when that case becomes real. Documented rather than silently ambiguous.
     */
    public function findForLogin(string $identifier): ?array
    {
        $stmt = $this->db->read()->prepare(
            'SELECT u.id, u.uid, u.tenant_id, u.role_id, u.email, u.username,
                    u.first_name, u.last_name, u.password_hash, u.status,
                    u.must_change_password, u.token_version, u.failed_attempts,
                    u.locked_until, u.two_factor_enabled,
                    r.slug  AS role_slug, r.level AS role_level,
                    t.status AS tenant_status, t.uid AS tenant_uid, t.name AS tenant_name,
                    t.timezone AS tenant_timezone
               FROM users u
               JOIN roles r ON r.id = u.role_id
          LEFT JOIN tenants t ON t.id = u.tenant_id
              -- Two DISTINCT placeholders, not :identifier twice. With
              -- PDO::ATTR_EMULATE_PREPARES => false, MySQL native prepares
              -- reject a reused named parameter with HY093.
              WHERE (u.email = :email OR u.username = :username)
                AND u.deleted_at IS NULL
           ORDER BY u.id ASC
              LIMIT 1'
        );

        $stmt->execute([':email' => $identifier, ':username' => $identifier]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Load a user by public uid, for verifying an access token.
     *
     * THE DATABASE ROW IS AUTHORITATIVE, NOT THE TOKEN. This is what makes the
     * tid claim a cross-check rather than a source of truth: if a user is moved
     * between schools or has their role changed, the token still carries the
     * old values, and comparing the two catches it.
     */
    public function findByUidForAuth(string $uid): ?array
    {
        $stmt = $this->db->read()->prepare(
            'SELECT u.id, u.uid, u.tenant_id, u.role_id, u.email, u.first_name, u.last_name,
                    u.status, u.must_change_password, u.token_version, u.two_factor_enabled,
                    r.slug AS role_slug, r.level AS role_level,
                    t.status AS tenant_status, t.uid AS tenant_uid, t.name AS tenant_name
               FROM users u
               JOIN roles r ON r.id = u.role_id
          LEFT JOIN tenants t ON t.id = u.tenant_id
              WHERE u.uid = :uid AND u.deleted_at IS NULL
              LIMIT 1'
        );

        $stmt->execute([':uid' => $uid]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function findByIdForAuth(int $id): ?array
    {
        $stmt = $this->db->read()->prepare(
            'SELECT u.id, u.uid, u.tenant_id, u.role_id, u.email, u.first_name, u.last_name,
                    u.status, u.must_change_password, u.token_version, u.two_factor_enabled, u.password_hash,
                    r.slug AS role_slug, r.level AS role_level,
                    t.status AS tenant_status, t.uid AS tenant_uid, t.name AS tenant_name
               FROM users u
               JOIN roles r ON r.id = u.role_id
          LEFT JOIN tenants t ON t.id = u.tenant_id
              WHERE u.id = :id AND u.deleted_at IS NULL
              LIMIT 1'
        );

        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Effective permissions: role grants, plus user grants, minus user revokes.
     *
     * Loaded fresh on every request rather than cached in the token. A
     * permission removed by an administrator therefore takes effect within one
     * request, not whenever the user's token happens to expire.
     *
     * @return string[]
     */
    public function effectivePermissions(int $userId, int $roleId): array
    {
        $stmt = $this->db->read()->prepare(
            "SELECT p.slug
               FROM role_permissions rp
               JOIN permissions p ON p.id = rp.permission_id
              WHERE rp.role_id = :role_id

              UNION

             SELECT p.slug
               FROM user_permissions up
               JOIN permissions p ON p.id = up.permission_id
              WHERE up.user_id = :user_id
                AND up.effect = 'grant'
                AND (up.expires_at IS NULL OR up.expires_at > NOW())"
        );

        $stmt->execute([':role_id' => $roleId, ':user_id' => $userId]);
        $granted = array_column($stmt->fetchAll(), 'slug');

        // Revokes are applied last and always win. An explicit revoke must be
        // impossible to override with a grant elsewhere.
        $stmt = $this->db->read()->prepare(
            "SELECT p.slug
               FROM user_permissions up
               JOIN permissions p ON p.id = up.permission_id
              WHERE up.user_id = :user_id AND up.effect = 'revoke'"
        );

        $stmt->execute([':user_id' => $userId]);
        $revoked = array_column($stmt->fetchAll(), 'slug');

        return array_values(array_diff($granted, $revoked));
    }

    /** The school's current academic year, for TenantContext. */
    public function currentAcademicYearId(?int $tenantId): ?int
    {
        if ($tenantId === null) {
            return null;
        }

        $stmt = $this->db->read()->prepare(
            'SELECT id FROM academic_years
              WHERE tenant_id = :tenant_id AND is_current = 1 AND deleted_at IS NULL
              LIMIT 1'
        );

        $stmt->execute([':tenant_id' => $tenantId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    // ── Narrow login-state writes ────────────────────────────────────────

    public function recordSuccessfulLogin(int $userId, string $ip): void
    {
        $stmt = $this->db->write()->prepare(
            'UPDATE users
                SET last_login_at = NOW(), last_login_ip = INET6_ATON(:ip),
                    failed_attempts = 0, locked_until = NULL
              WHERE id = :id'
        );

        $stmt->execute([':ip' => $ip, ':id' => $userId]);
    }

    /**
     * Increment the failure counter and lock the account past a threshold.
     *
     * Progressive rather than fixed: 5 failures lock for 15 minutes, 10 for an
     * hour. A fixed short lockout barely inconveniences an automated attacker;
     * a fixed long one turns a forgotten password into a support call.
     */
    public function recordFailedLogin(int $userId): int
    {
        $this->db->write()
            ->prepare('UPDATE users SET failed_attempts = failed_attempts + 1 WHERE id = :id')
            ->execute([':id' => $userId]);

        $stmt = $this->db->read()->prepare('SELECT failed_attempts FROM users WHERE id = :id');
        $stmt->execute([':id' => $userId]);
        $attempts = (int) $stmt->fetchColumn();

        $lockMinutes = match (true) {
            $attempts >= 10 => 60,
            $attempts >= 5  => 15,
            default         => 0,
        };

        if ($lockMinutes > 0) {
            $this->db->write()->prepare(
                'UPDATE users SET locked_until = DATE_ADD(NOW(), INTERVAL :minutes MINUTE) WHERE id = :id'
            )->execute([':minutes' => $lockMinutes, ':id' => $userId]);
        }

        return $attempts;
    }

    public function updatePasswordHash(int $userId, string $hash, bool $clearMustChange = true): void
    {
        $sql = 'UPDATE users
                   SET password_hash = :hash, password_changed_at = NOW()'
             . ($clearMustChange ? ', must_change_password = 0' : '')
             . ' WHERE id = :id';

        $this->db->write()->prepare($sql)->execute([':hash' => $hash, ':id' => $userId]);
    }

    /**
     * Write the login attempt to history.
     *
     * Recorded for EVERY attempt, successful or not, and user_id is nullable
     * because a failed attempt against an unknown address has no user to point
     * at. The attempted password is never stored, not even hashed.
     */
    public function recordHistory(?int $userId, ?int $tenantId, string $identifier,
                                  string $result, string $ip, string $userAgent,
                                  string $requestId): void
    {
        $stmt = $this->db->write()->prepare(
            'INSERT INTO login_history
                (tenant_id, user_id, identifier, result, ip_address, user_agent, device_hash, request_id)
             VALUES (:tenant_id, :user_id, :identifier, :result, INET6_ATON(:ip), :ua, :device, :request_id)'
        );

        $stmt->execute([
            ':tenant_id'  => $tenantId,
            ':user_id'    => $userId,
            ':identifier' => mb_substr($identifier, 0, 191),
            ':result'     => $result,
            ':ip'         => $ip,
            ':ua'         => mb_substr($userAgent, 0, 255),
            ':device'     => $userAgent === '' ? null : hash('sha256', $userAgent),
            ':request_id' => $requestId,
        ]);
    }
}
