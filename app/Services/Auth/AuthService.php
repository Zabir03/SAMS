<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Core\Logger;
use App\Core\Request;
use App\Exceptions\AuthenticationException;
use App\Exceptions\SubscriptionException;
use App\Repositories\AuthUserRepository;
use App\Services\Tenant\TenantContext;

/**
 * The login flow, start to finish.
 *
 * The ordering of the checks below is a security property, not a style choice.
 * In particular, the password is verified BEFORE the account status is
 * examined. Checking status first would let an attacker who has NOT got the
 * password learn that an account is locked or suspended — which confirms the
 * account exists, and for a school confirms that a particular person is
 * associated with it.
 */
final class AuthService
{
    public function __construct(
        private readonly AuthUserRepository $users,
        private readonly TokenService $tokens,
        private readonly PasswordService $passwords,
        private readonly LoginThrottleService $throttle,
        private readonly Logger $logger,
    ) {}

    /**
     * @return array{user:array,access:array,refresh:array,permissions:array<string>}
     * @throws AuthenticationException|SubscriptionException
     */
    public function login(string $identifier, string $password, Request $request): array
    {
        // 1. Throttle first, before any database work. An attacker should not be
        //    able to make us do expensive Argon2 hashing a thousand times.
        $this->throttle->check($identifier, $request->ip);

        $user = $this->users->findForLogin($identifier);

        // 2. No such user. Run a dummy hash so the response takes the same time
        //    as a real failure, then return the SAME message a wrong password
        //    gets. Any difference makes this endpoint a user-enumeration oracle.
        if ($user === null) {
            $this->passwords->fakeVerify();
            $this->throttle->recordFailure($identifier, $request->ip);
            $this->users->recordHistory(null, null, $identifier, 'unknown_user',
                $request->ip, $request->userAgent, $request->requestId);

            throw new AuthenticationException($this->genericFailureMessage());
        }

        // 3. A locked account still gets its password verified, so the timing
        //    and the message match the unknown-user path.
        $isLocked = $user['locked_until'] !== null && strtotime((string) $user['locked_until']) > time();

        // 4. Verify the password.
        if (!$this->passwords->verify($password, (string) $user['password_hash'])) {
            $attempts = $this->users->recordFailedLogin((int) $user['id']);
            $this->throttle->recordFailure($identifier, $request->ip);
            $this->users->recordHistory((int) $user['id'], $user['tenant_id'], $identifier,
                'bad_password', $request->ip, $request->userAgent, $request->requestId);

            $this->logger->info('Failed login', [
                'user_id' => $user['id'], 'attempts' => $attempts, 'ip' => $request->ip,
            ]);

            throw new AuthenticationException($this->genericFailureMessage());
        }

        // ── The password is correct. Only now do account-state checks run, and
        //    only now may the messages be specific — a caller who reaches this
        //    point already knows the credentials, so nothing is being disclosed.

        if ($isLocked) {
            $this->users->recordHistory((int) $user['id'], $user['tenant_id'], $identifier,
                'locked', $request->ip, $request->userAgent, $request->requestId);

            throw new AuthenticationException(
                'This account is temporarily locked after several failed attempts. Please try again shortly.'
            );
        }

        if ($user['status'] !== 'active') {
            $this->users->recordHistory((int) $user['id'], $user['tenant_id'], $identifier,
                'inactive', $request->ip, $request->userAgent, $request->requestId);

            throw new AuthenticationException(
                'This account is not active. Please contact your school administrator.'
            );
        }

        if ((bool) $user['two_factor_enabled']) {
            // No MFA challenge is implemented yet. Never issue an
            // unchallenged session for an account that requires one.
            throw new AuthenticationException('Additional authentication is required. Contact support.');
        }

        // 5. Tenant status. A suspended school may still sign in — read-only —
        //    so an administrator can see the invoice and pay it. Locking them
        //    out entirely would make renewal impossible.
        if ($user['tenant_id'] !== null) {
            if (!TenantAccessPolicy::maySignIn($user)) {
                $this->users->recordHistory((int) $user['id'], $user['tenant_id'], $identifier,
                    'tenant_suspended', $request->ip, $request->userAgent, $request->requestId);

                throw new SubscriptionException(
                    'This school\'s account is not currently active. Please contact support.'
                );
            }
        }

        // 6. Transparently upgrade the hash if the parameters have changed since
        //    it was created — for example after moving to a host with Argon2.
        if ($this->passwords->needsRehash((string) $user['password_hash'])) {
            $this->users->updatePasswordHash((int) $user['id'], $this->passwords->hash($password), false);
        }

        // 7. Issue tokens.
        $access  = $this->tokens->issueAccessToken($user, (string) $user['role_slug']);
        $refresh = $this->tokens->issueRefreshToken($user, null, [
            'ip'         => $request->ip,
            'user_agent' => $request->userAgent,
            'label'      => $this->deviceLabel($request->userAgent),
        ]);

        $this->users->recordSuccessfulLogin((int) $user['id'], $request->ip);
        $this->throttle->recordSuccess($identifier);
        $this->users->recordHistory((int) $user['id'], $user['tenant_id'], $identifier,
            'success', $request->ip, $request->userAgent, $request->requestId);

        $permissions = $this->users->effectivePermissions((int) $user['id'], (int) $user['role_id']);

        $this->logger->info('Successful login', [
            'user_id' => $user['id'], 'tenant_id' => $user['tenant_id'], 'role' => $user['role_slug'],
        ]);

        return [
            'user'        => $this->publicUser($user),
            'access'      => $access,
            'refresh'     => $refresh,
            'permissions' => $permissions,
        ];
    }

    /**
     * Exchange a refresh token for a new pair.
     *
     * The user row is re-read every time, so a user deactivated or moved
     * between schools since the last refresh cannot keep renewing a session.
     */
    public function refresh(string $refreshToken, Request $request): array
    {
        return $this->tokens->rotateRefreshToken($refreshToken, function (array $existing) use ($request): ?array {
            $user = $this->users->findByIdForAuth($existing['user_id']);

            if ($user === null || $user['status'] !== 'active'
                || (bool) $user['two_factor_enabled'] || !TenantAccessPolicy::maySignIn($user)) {
                $this->tokens->revokeFamily($existing['family_id'], 'account_unavailable');

                return null;
            }

            $access = $this->tokens->issueAccessToken($user, (string) $user['role_slug']);
            $newRefresh = $this->tokens->issueRefreshToken($user, $existing['family_id'], [
                'ip'         => $request->ip,
                'user_agent' => $request->userAgent,
                'label'      => $this->deviceLabel($request->userAgent),
            ]);
            $this->tokens->markRotated($existing['id'], $newRefresh['id']);

            return [
                'user'        => $this->publicUser($user),
                'access'      => $access,
                'refresh'     => $newRefresh,
                'permissions' => $this->users->effectivePermissions((int) $user['id'], (int) $user['role_id']),
            ];
        });
    }

    public function logout(string $refreshToken): void
    {
        $this->tokens->revokeRefreshToken($refreshToken, 'logout');
    }

    public function logoutEverywhere(int $userId): void
    {
        $this->tokens->revokeAllForUser($userId, 'logout_all');
    }

    /**
     * Change a password, with the current one required.
     *
     * Requiring the current password is what stops a stolen access token being
     * escalated into permanent account takeover — the attacker can act as the
     * user for fifteen minutes, but cannot lock the real owner out.
     *
     * Every session is ended afterwards, including the caller's. If the reason
     * for the change was "I think someone has my password", leaving their other
     * sessions alive would defeat the point.
     */
    public function changePassword(TenantContext $context, string $current, string $new): void
    {
        $user = $this->users->findByIdForAuth($context->userId());

        if ($user === null) {
            throw new AuthenticationException('Account not found.');
        }

        if (!$this->passwords->verify($current, (string) $user['password_hash'])) {
            $this->logger->warning('Password change refused — current password incorrect',
                $context->toLogContext());

            throw new AuthenticationException('The current password is incorrect.');
        }

        $this->passwords->validate($new, (string) $user['role_slug'], [
            $user['first_name'], $user['last_name'], $user['email'], $user['tenant_name'] ?? '',
        ]);

        if ($this->passwords->verify($new, (string) $user['password_hash'])) {
            throw new AuthenticationException('The new password must be different from the current one.');
        }

        $this->users->updatePasswordHash($context->userId(), $this->passwords->hash($new));
        $this->tokens->revokeAllForUser($context->userId(), 'password_change');

        $this->logger->info('Password changed', $context->toLogContext());
    }

    /** The user fields safe to return to a client. */
    private function publicUser(array $user): array
    {
        return [
            'uid'                  => $user['uid'],
            'first_name'           => $user['first_name'],
            'last_name'            => $user['last_name'] ?? null,
            'email'                => $user['email'],
            'role'                 => $user['role_slug'],
            'must_change_password' => (bool) $user['must_change_password'],
            'tenant'               => $user['tenant_id'] === null ? null : [
                'uid'  => $user['tenant_uid'] ?? null,
                'name' => $user['tenant_name'] ?? null,
            ],
        ];
    }

    /** A readable device name for the "active sessions" screen. */
    private function deviceLabel(string $userAgent): string
    {
        $browser = match (true) {
            str_contains($userAgent, 'Edg')     => 'Edge',
            str_contains($userAgent, 'Chrome')  => 'Chrome',
            str_contains($userAgent, 'Firefox') => 'Firefox',
            str_contains($userAgent, 'Safari')  => 'Safari',
            default                             => 'Browser',
        };

        $platform = match (true) {
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'iPhone'), str_contains($userAgent, 'iPad') => 'iOS',
            str_contains($userAgent, 'Mac')     => 'macOS',
            str_contains($userAgent, 'Linux')   => 'Linux',
            default                             => 'Unknown device',
        };

        return "{$browser} on {$platform}";
    }

    /**
     * ONE message for every credential failure.
     *
     * "No account with that email" and "wrong password" must be
     * indistinguishable, or the login form becomes a tool for confirming who
     * attends the school.
     */
    private function genericFailureMessage(): string
    {
        return 'The email address or password is incorrect.';
    }
}
