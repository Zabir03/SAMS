<?php

declare(strict_types=1);

namespace App\Core;

use App\Exceptions\AppException;
use App\Exceptions\TenantViolationException;
use App\Support\ApiResponse;

/**
 * Turns any throwable into a safe response, and makes sure it is logged.
 *
 * THE RULE: an AppException is an EXPECTED outcome and its message is safe to
 * show the user. Anything else is a BUG, and its message must never reach the
 * client — PDOException messages carry table names and SQL fragments, TypeError
 * messages carry absolute file paths. Both are reconnaissance for an attacker
 * and noise for a school secretary.
 */
final class ErrorHandler
{
    public function __construct(
        private readonly Logger $logger,
        private readonly bool $debug = false,
    ) {}

    /** Convert PHP notices and warnings into exceptions so nothing is silently ignored. */
    public function register(): void
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }

            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        // A fatal error bypasses the try/catch in Application, so it is caught
        // here. Without this, a memory exhaustion produces a blank white page
        // and no log line — the hardest kind of bug to diagnose from a support
        // ticket.
        register_shutdown_function(function (): void {
            $error = error_get_last();

            if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                $this->logger->critical('Fatal error', [
                    'message' => $error['message'],
                    'file'    => $error['file'],
                    'line'    => $error['line'],
                ]);

                if (!headers_sent()) {
                    http_response_code(500);
                    header('Content-Type: application/json');
                    echo json_encode([
                        'success' => false,
                        'message' => 'Something went wrong. Please try again.',
                        'data'    => null,
                    ]);
                }
            }
        });
    }

    public function handle(\Throwable $e, Request $request): Response
    {
        // A tenant violation is a SECURITY INCIDENT, not an error. Logged at
        // CRITICAL with everything needed to investigate, and answered with a
        // bare 404 that reveals nothing.
        if ($e instanceof TenantViolationException) {
            $this->logger->critical('TENANT ISOLATION VIOLATION', [
                'exception'  => $e->getMessage(),
                'path'       => $request->path,
                'method'     => $request->method,
                'ip'         => $request->ip,
                'user_agent' => $request->userAgent,
                'file'       => $e->getFile() . ':' . $e->getLine(),
            ]);

            return ApiResponse::error($e->publicMessage(), 404);
        }

        if ($e instanceof AppException) {
            // Expected outcomes. Logged at info/warning for pattern analysis —
            // a spike in 403s is worth noticing — but never as an error.
            $this->logger->log(
                $e->statusCode() >= 500 ? Logger::ERROR : Logger::INFO,
                $e->getMessage(),
                ['path' => $request->path, 'status' => $e->statusCode()] + $e->context()
            );

            return ApiResponse::error($e->getMessage(), $e->statusCode(), $e->errors());
        }

        if ($e instanceof \InvalidArgumentException) {
            // Thrown by BaseRepository for an unknown filter or sort column.
            // The message names a column, not internals, so it is safe and
            // genuinely useful to an API consumer.
            return ApiResponse::error($e->getMessage(), 422);
        }

        // Everything else is a bug.
        $this->logger->error('Unhandled exception', [
            'exception' => $e::class,
            'message'   => $e->getMessage(),
            'file'      => $e->getFile() . ':' . $e->getLine(),
            'path'      => $request->path,
            'method'    => $request->method,
            'trace'     => array_slice(explode("\n", $e->getTraceAsString()), 0, 15),
        ]);

        if ($this->debug) {
            return ApiResponse::error($e->getMessage(), 500, [
                'exception' => [$e::class],
                'location'  => [$e->getFile() . ':' . $e->getLine()],
                'trace'     => array_slice(explode("\n", $e->getTraceAsString()), 0, 10),
            ]);
        }

        return ApiResponse::error('Something went wrong. Please try again.', 500);
    }
}
