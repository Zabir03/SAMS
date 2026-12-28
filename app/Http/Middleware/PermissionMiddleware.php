<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Tenant\TenantContext;
use App\Support\ApiResponse;

/**
 * Checks a single permission, named per route as 'permission:student.create'.
 *
 * THIS IS THE COARSE GATE ONLY. It answers "may this role do X at all?" — never
 * "may this user do X to THIS record?". The second question is answered in the
 * service layer against faculty_assignments, parent_students or ownership.
 *
 * A teacher holding attendance.mark still cannot mark a class they are not
 * assigned to. Permissions alone have never prevented IDOR and this class does
 * not pretend otherwise.
 */
final class PermissionMiddleware implements MiddlewareInterface
{
    /** @var string[] Any ONE of these satisfies the gate. */
    private array $required = [];

    public function __construct(private readonly Logger $logger) {}

    /**
     * Configure the required permission(s) from the route declaration.
     *
     * 'student.create'                      — must hold exactly this
     * 'student.view|student.view.assigned'  — ANY ONE is enough
     *
     * The any-of form exists because different roles reach the same endpoint
     * through differently-scoped permissions: an admin holds `student.view`, a
     * teacher `student.view.assigned`, a parent `student.view.children`. The
     * gate lets all three through; the SERVICE then narrows what each actually
     * sees. Collapsing those into one broad permission would hand a parent the
     * whole school.
     *
     * Returns a CLONE — the container caches this middleware as a singleton, so
     * mutating it would change every other route's requirement.
     */
    public function withArgument(string $permissions): self
    {
        $clone = clone $this;
        $clone->required = array_values(array_filter(array_map('trim', explode('|', $permissions))));

        return $clone;
    }

    public function handle(Request $request, callable $next): Response
    {
        /** @var TenantContext|null $context */
        $context = $request->attribute('tenant');

        if ($context === null) {
            $this->logger->critical('PermissionMiddleware ran without a tenant context', [
                'path' => $request->path,
            ]);

            return ApiResponse::error('Authentication required.', 401);
        }

        if ($this->required === []) {
            // A permission gate with nothing to check is a wiring mistake, and
            // silently allowing the request would be the worst possible
            // interpretation of it.
            $this->logger->critical('PermissionMiddleware registered with no permission', [
                'path' => $request->path,
            ]);

            return ApiResponse::error('You do not have permission to perform this action.', 403);
        }

        // Exact match, never a prefix. 'attendance.view.assigned' must NOT
        // satisfy a check for 'attendance.view' — the latter is school-wide and
        // the former is deliberately narrower.
        if (!$context->canAny(...$this->required)) {
            $this->logger->info('Permission denied', $context->toLogContext() + [
                'required' => implode('|', $this->required),
                'path'     => $request->path,
            ]);

            return ApiResponse::error(
                'You do not have permission to perform this action.',
                403
            );
        }

        return $next($request);
    }
}
