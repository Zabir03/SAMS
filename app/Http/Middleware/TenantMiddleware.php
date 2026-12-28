<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Container;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Tenant\TenantContext;
use App\Support\ApiResponse;

/**
 * Builds TenantContext and registers it for this request.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * THIS IS WHERE THE CLIENT'S tenant_id GOES TO DIE.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * The tenant is derived from the authenticated user's DATABASE ROW, loaded by
 * AuthenticateMiddleware. Any tenant_id the client supplied — in the body, the
 * query string, or a header — is detected here and DISCARDED, and its presence
 * is treated as a probe worth logging.
 *
 * Runs AFTER authentication and BEFORE permissions, because you cannot know
 * which school someone belongs to before you know who they are, and you cannot
 * meaningfully check a permission before you know the school.
 */
final class TenantMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly Container $container,
        private readonly \App\Repositories\AuthUserRepository $users,
        private readonly Logger $logger,
    ) {}

    public function handle(Request $request, callable $next): Response
    {
        $user = $request->attribute('auth_user');

        if ($user === null) {
            // Reaching here without authentication is a routing bug: this
            // middleware must never be registered without AuthenticateMiddleware
            // ahead of it. Fail closed and loudly.
            $this->logger->critical('TenantMiddleware ran without an authenticated user', [
                'path' => $request->path,
            ]);

            return ApiResponse::error('Authentication required.', 401);
        }

        // ── Detect and discard any client-supplied tenant identifier ─────
        $supplied = $request->input('tenant_id')
            ?? $request->query('tenant_id')
            ?? $request->header('x-tenant-id');

        if ($supplied !== null) {
            $actual = $user['tenant_id'] === null ? null : (int) $user['tenant_id'];

            // A mismatch is someone testing whether the parameter is honoured.
            // Worth a CRITICAL line even though the value is being ignored:
            // this is the signature of an attacker mapping the application.
            if ((string) $supplied !== (string) $actual) {
                $this->logger->critical('Client supplied a mismatched tenant_id — discarded', [
                    'supplied'  => (string) $supplied,
                    'actual'    => $actual,
                    'user_id'   => $user['id'],
                    'path'      => $request->path,
                    'method'    => $request->method,
                    'ip'        => $request->ip,
                ]);
            }
            // Either way it is ignored. Nothing downstream ever reads it.
        }

        $tenantId = $user['tenant_id'] === null ? null : (int) $user['tenant_id'];

        $context = new TenantContext(
            tenantId:       $tenantId,
            userId:         (int) $user['id'],
            userUid:        (string) $user['uid'],
            roleSlug:       (string) $user['role_slug'],
            roleLevel:      (int) $user['role_level'],
            permissions:    $this->users->effectivePermissions((int) $user['id'], (int) $user['role_id']),
            tenantUid:      $user['tenant_uid'] ?? null,
            tenantName:     $user['tenant_name'] ?? null,
            academicYearId: $this->users->currentAcademicYearId($tenantId),
            impersonatorId: $request->attribute('auth_claims')['act'] ?? null,
        );

        // Registered as an instance so every repository resolved for the rest of
        // THIS request receives this exact object. Request-scoped by
        // construction — there is no way for one request's context to leak into
        // another, because the container is rebuilt per request.
        $this->container->instance(TenantContext::class, $context);
        $request->setAttribute('tenant', $context);

        return $next($request);
    }
}
