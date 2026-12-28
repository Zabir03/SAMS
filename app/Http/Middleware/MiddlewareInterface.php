<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Request;
use App\Core\Response;

/**
 * Middleware pipeline contract.
 *
 * Each middleware either returns a Response (short-circuiting the pipeline —
 * how a 401 or 429 is produced without ever reaching a controller) or calls
 * $next to continue.
 */
interface MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response;
}
