<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The path exists but not under this HTTP verb.
 *
 * Deliberately 405 rather than 404. This is the ONE case where being specific
 * leaks nothing: the caller already knew the path, so telling them the verb is
 * wrong reveals no new information — and it turns an hour of "why is my PUT
 * 404ing" into a five-second fix.
 *
 * Contrast with a cross-tenant record, which must always be 404: there,
 * specificity would confirm the record exists somewhere.
 */
final class MethodNotAllowedException extends AppException
{
    protected int $statusCode = 405;
}
