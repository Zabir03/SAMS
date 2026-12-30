<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\AuthenticationException;
use App\Repositories\AuthUserRepository;
use App\Services\Auth\TokenService;
use App\Services\Auth\TenantAccessPolicy;
use App\Support\ApiResponse;

/**
 * Verifies the access token and loads the authenticated user.
 *
 * FOUR CHECKS, IN THIS ORDER — each cheap one before each expensive one:
 *   1. Signature, algorithm, expiry, issuer, audience   (no database)
 *   2. jti denylist                                     (one indexed lookup)
 *   3. The user row — status, deletion, token_version   (one indexed lookup)
 *   4. tid cross-check against the DATABASE tenant      (free, already loaded)
 *
 * Check 4 is the one that matters most. The token's `tid` claim is NEVER used
 * to scope a query. It is compared against the tenant on the user's database
 * row, and a mismatch rejects the token. That catches a user moved between
 * schools whose old token is still within its fifteen-minute life, and it means
 * a forged or tampered claim gains nothing even if the signature somehow held.
 */
final class AuthenticateMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly TokenService $tokens,
        private readonly AuthUserRepository $users,
        private readonly Logger $logger,
    ) {}

    public function handle(Request $request, callable $next): Response
    {
        $token = $request->bearerToken();

        if ($token === null) {
            return ApiResponse::error('Authentication required.', 401);
        }

        try {
            $claims = $this->tokens->verifyAccessToken($token);
        } catch (AuthenticationException $e) {
            // The specific reason goes to the log, not the client. Telling an
            // attacker "expired" versus "bad signature" tells them whether they
            // have a real token to work with.
            $this->logger->info('Token rejected', ['reason' => $e->getMessage(), 'ip' => $request->ip]);

            return ApiResponse::error('Your session has expired. Please sign in again.', 401);
        }

        if ($this->tokens->isRevoked((string) $claims['jti'])) {
            return ApiResponse::error('Your session has ended. Please sign in again.', 401);
        }

        $user = $this->users->findByUidForAuth((string) $claims['sub']);

        if ($user === null || $user['status'] !== 'active') {
            return ApiResponse::error('Your session is no longer valid. Please sign in again.', 401);
        }

        if ((bool) $user['two_factor_enabled']) {
            return ApiResponse::error('Additional authentication is required. Contact support.', 401);
        }

        if (!TenantAccessPolicy::mayUseRoute($user, $request->method, $request->path)) {
            return ApiResponse::error('This school account cannot perform this action.', 402);
        }

        // token_version: bumped on password change, role change and logout-all.
        // Every token issued before the bump is dead, without needing a
        // denylist row for each one.
        if ((int) $claims['ver'] !== (int) $user['token_version']) {
            return ApiResponse::error('Your session has ended. Please sign in again.', 401);
        }

        // THE CROSS-CHECK. Claim versus database row.
        $claimTenant = $claims['tid'] === null ? null : (int) $claims['tid'];
        $rowTenant   = $user['tenant_id'] === null ? null : (int) $user['tenant_id'];

        if ($claimTenant !== $rowTenant) {
            $this->logger->critical('Token tenant claim does not match the user record', [
                'user_id'      => $user['id'],
                'claim_tenant' => $claimTenant,
                'row_tenant'   => $rowTenant,
                'ip'           => $request->ip,
                'jti'          => $claims['jti'] ?? null,
            ]);

            return ApiResponse::error('Your session is no longer valid. Please sign in again.', 401);
        }

        // A user who must change their password may reach only the auth
        // endpoints. 428 is precise enough for the client to redirect, and the
        // caller is already authenticated so nothing is disclosed.
        if ((bool) $user['must_change_password']
            && !str_starts_with($request->path, '/api/v1/auth/')) {
            return ApiResponse::error('You must change your password before continuing.', 428);
        }

        $request->setAttribute('auth_user', $user);
        $request->setAttribute('auth_claims', $claims);

        return $next($request);
    }
}
