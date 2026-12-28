<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Duplicate attendance session, timetable clash, or a version conflict.
 */
class ConflictException extends AppException
{
    protected int $statusCode = 409;
}
