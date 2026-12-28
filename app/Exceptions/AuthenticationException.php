<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * No valid credentials. The client should refresh its token or sign in again.
 */
class AuthenticationException extends AppException
{
    protected int $statusCode = 401;
}
