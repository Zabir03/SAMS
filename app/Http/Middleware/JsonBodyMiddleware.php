<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Request;
use App\Core\Response;
use App\Support\ApiResponse;

/**
 * Rejects malformed JSON with a clear 400 rather than letting an empty body
 * reach a controller and surface as a confusing validation failure.
 */
final class JsonBodyMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        $needsBody = in_array($request->method, ['POST', 'PUT', 'PATCH'], true);

        if ($needsBody && $request->rawBody !== '' && $request->isJson()) {
            json_decode($request->rawBody);

            if (json_last_error() !== JSON_ERROR_NONE) {
                return ApiResponse::error(
                    'Request body is not valid JSON: ' . json_last_error_msg(),
                    400
                );
            }
        }

        return $next($request);
    }
}
