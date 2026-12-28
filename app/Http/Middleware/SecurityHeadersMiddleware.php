<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Request;
use App\Core\Response;

/**
 * Security headers on every response, including error responses.
 *
 * Applied FIRST in the pipeline so it wraps everything — a 500 produced deep in
 * the stack still gets its headers. Headers only present on happy paths are a
 * common and pointless gap.
 */
final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        $response = $next($request);

        $response->header('X-Content-Type-Options', 'nosniff')
                 ->header('X-Frame-Options', 'DENY')
                 ->header('Referrer-Policy', 'strict-origin-when-cross-origin')
                 ->header('Permissions-Policy', 'geolocation=(), microphone=(), camera=()')
                 ->header('X-Request-Id', $request->requestId);

        // HSTS only over HTTPS. Sending it over plain HTTP is meaningless and,
        // on a local dev machine, actively annoying — it pins localhost to
        // HTTPS in the browser for a year.
        if (($_SERVER['HTTPS'] ?? '') === 'on' || ($request->header('x-forwarded-proto') === 'https')) {
            $response->header('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // Authenticated API responses must never be cached by a shared proxy.
        // One school's dashboard served to another from a cache would be a
        // tenant leak that no amount of query scoping could prevent.
        if (str_starts_with($request->path, '/api/')) {
            $response->header('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
