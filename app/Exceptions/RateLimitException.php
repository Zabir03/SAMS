<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Too many requests.
 */
class RateLimitException extends AppException
{
    protected int $statusCode = 429;
}
