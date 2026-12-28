<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * No such record IN THIS TENANT. Also returned for another tenant's rows, deliberately.
 */
class NotFoundException extends AppException
{
    protected int $statusCode = 404;
}
