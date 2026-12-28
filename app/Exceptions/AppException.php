<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Base for every exception this application throws deliberately.
 *
 * The distinction that matters: an AppException is an EXPECTED outcome
 * (validation failed, record not found, permission denied) and its message is
 * safe to show the user. Anything else — a TypeError, a PDOException — is a
 * BUG, and its message must never reach the client, because those messages
 * contain table names, file paths and SQL fragments.
 *
 * ErrorHandler relies on exactly this split.
 */
class AppException extends \RuntimeException
{
    protected int $statusCode = 500;

    /** @var array<string,array<string>> */
    protected array $errors = [];

    /** @var array<string,mixed> Extra context for the log, never for the response. */
    protected array $context = [];

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    /** @return array<string,array<string>> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** @return array<string,mixed> */
    public function context(): array
    {
        return $this->context;
    }

    public function withErrors(array $errors): static
    {
        $this->errors = $errors;

        return $this;
    }

    public function withContext(array $context): static
    {
        $this->context = $context;

        return $this;
    }
}
