<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Authenticated, but lacking the permission or record-level right.
 */
class AuthorizationException extends AppException
{
    protected int $statusCode = 403;
}
