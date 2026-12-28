<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Handles one kind of queued job.
 *
 * Handlers must be IDEMPOTENT. A worker can die after doing the work but before
 * marking the job complete, so the job will run again — and a handler that
 * assumes it runs exactly once will double-charge, double-email, or
 * double-write. "At least once" is what a database queue can promise; "exactly
 * once" is the handler's job.
 */
interface JobHandlerInterface
{
    /** @param array<string,mixed> $payload */
    public function handle(array $payload, ?int $tenantId): void;
}
