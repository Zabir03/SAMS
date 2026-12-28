<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Subscription expired or suspended, and a write was attempted.
 */
class SubscriptionException extends AppException
{
    protected int $statusCode = 402;
}
