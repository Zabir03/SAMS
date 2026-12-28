<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Input failed validation. Carries a field-keyed error bag for the 422 response.
 */
class ValidationException extends AppException
{
    protected int $statusCode = 422;
}
