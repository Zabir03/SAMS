<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * A cross-tenant access attempt reached code that should have been unreachable.
 *
 * TREATED AS A SECURITY INCIDENT, NOT AN ERROR.
 *   * always logged at CRITICAL with user, tenant, IP, endpoint and payload
 *   * in production, alerts the platform owner
 *   * returns 404 to the client, never 403 — a 403 would confirm that a record
 *     with that identifier exists somewhere, which is itself a leak across the
 *     tenant boundary
 *
 * If one of these ever fires in production, something in the five-layer
 * isolation design has failed and it needs investigating that day.
 */
final class TenantViolationException extends AppException
{
    protected int $statusCode = 404;

    /** The message shown to the client. The real message goes to the log only. */
    public function publicMessage(): string
    {
        return 'Resource not found.';
    }
}
