<?php

declare(strict_types=1);

namespace App\Services\Queue;

use App\Core\Database;
use App\Core\Logger;
use App\Support\Uid;

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * DATABASE-BACKED QUEUE.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Redis is not available on shared hosting, so v1 uses MySQL. QueueInterface
 * means swapping it later touches this class alone.
 *
 * THE CLAIMING PROBLEM, AND WHY `SKIP LOCKED` SOLVES IT
 * ─────────────────────────────────────────────────────
 * Cron fires the worker every minute. If a run takes seventy seconds, two
 * workers are alive at once. The naive claim —
 *
 *     SELECT ... WHERE reserved_at IS NULL LIMIT 10;   then   UPDATE ...
 *
 * — has both workers select the SAME ten rows in the gap between the select
 * and the update. Every job runs twice. For an email queue that means every
 * parent gets two absence alerts, which is the kind of bug a school notices
 * immediately and never quite forgives.
 *
 * `SELECT ... FOR UPDATE SKIP LOCKED` (MySQL 8.0+) makes the read itself
 * exclusive: the second worker does not block waiting for the first worker's
 * rows, it silently SKIPS them and takes the next ten. Claiming becomes atomic
 * without a lock table, without a leader election, and without the throughput
 * collapse that plain `FOR UPDATE` would cause.
 *
 * The reservation is still time-boxed. A worker killed mid-job (a shared host
 * OOM, a deploy) leaves its rows reserved forever otherwise, so stale
 * reservations are released after a timeout and retried.
 */
final class DatabaseQueue
{
    /** A reservation older than this is assumed to belong to a dead worker. */
    private const RESERVATION_TIMEOUT_MINUTES = 15;

    public function __construct(
        private readonly Database $db,
        private readonly Logger $logger,
    ) {}

    /**
     * Add a job.
     *
     * @param array<string,mixed> $payload
     */
    public function push(string $jobClass, array $payload, ?int $tenantId = null,
                         string $queue = 'default', int $delaySeconds = 0,
                         int $priority = 5): string
    {
        $uid = Uid::generate();

        $this->db->write()->prepare(
            'INSERT INTO jobs (uid, queue, tenant_id, job_class, payload, priority,
                               attempts, max_attempts, available_at)
             VALUES (:uid, :queue, :tenant_id, :job_class, :payload, :priority,
                     0, 5, DATE_ADD(NOW(), INTERVAL :delay SECOND))'
        )->execute([
            ':uid'       => $uid,
            ':queue'     => $queue,
            ':tenant_id' => $tenantId,
            ':job_class' => $jobClass,
            ':payload'   => json_encode($payload, JSON_THROW_ON_ERROR),
            ':priority'  => $priority,
            ':delay'     => $delaySeconds,
        ]);

        return $uid;
    }

    /**
     * Claim up to $limit jobs for this worker.
     *
     * The SELECT and the UPDATE happen inside ONE transaction, and the SELECT
     * holds exclusive locks on the rows it returns. A parallel worker skips
     * them entirely rather than waiting.
     *
     * @return array<array<string,mixed>>
     */
    public function claim(int $limit = 10, string $queue = 'default', ?string $workerId = null): array
    {
        $workerId ??= gethostname() . ':' . getmypid();

        return $this->db->transaction(function (\PDO $pdo) use ($limit, $queue, $workerId): array {
            $select = $pdo->prepare(
                // `queue` is selected because bury() writes it to failed_jobs
                // and retry() reads it back. Without it a buried job silently
                // returned to the DEFAULT queue on retry and was never picked
                // up by the worker watching its own queue — a job that looks
                // requeued and never runs.
                'SELECT id, uid, queue, tenant_id, job_class, payload, attempts, max_attempts
                   FROM jobs
                  WHERE queue = :queue
                    AND reserved_at IS NULL
                    AND available_at <= NOW()
               ORDER BY priority ASC, id ASC
                  LIMIT ' . (int) $limit . '
             FOR UPDATE SKIP LOCKED'
            );

            $select->execute([':queue' => $queue]);
            $jobs = $select->fetchAll();

            if ($jobs === []) {
                return [];
            }

            $reserve = $pdo->prepare(
                'UPDATE jobs
                    SET reserved_at = NOW(), reserved_by = :worker, attempts = attempts + 1
                  WHERE id = :id'
            );

            foreach ($jobs as $job) {
                $reserve->execute([':worker' => $workerId, ':id' => $job['id']]);
            }

            return $jobs;
        });
    }

    /** A job finished successfully — remove it. */
    public function complete(int $jobId): void
    {
        $this->db->write()->prepare('DELETE FROM jobs WHERE id = :id')->execute([':id' => $jobId]);
    }

    /**
     * A job threw. Retry with exponential backoff, or bury it.
     *
     * Backoff matters on a shared host: a job failing because SMTP is briefly
     * down should not retry four times a minute and neither hammer the provider
     * nor fill the log. 1, 5, 15, 60 minutes gives a transient outage room to
     * resolve itself.
     */
    public function fail(array $job, \Throwable $exception): void
    {
        $attempts    = (int) $job['attempts'];
        $maxAttempts = (int) ($job['max_attempts'] ?: 5);

        if ($attempts >= $maxAttempts) {
            $this->bury($job, $exception);

            return;
        }

        $delayMinutes = match ($attempts) {
            1       => 1,
            2       => 5,
            3       => 15,
            default => 60,
        };

        $this->db->write()->prepare(
            'UPDATE jobs
                SET reserved_at = NULL, reserved_by = NULL,
                    available_at = DATE_ADD(NOW(), INTERVAL :delay MINUTE)
              WHERE id = :id'
        )->execute([':delay' => $delayMinutes, ':id' => $job['id']]);

        $this->logger->warning('Job failed, will retry', [
            'job_uid'  => $job['uid'],
            'class'    => $job['job_class'],
            'attempt'  => $attempts,
            'retry_in' => $delayMinutes . ' minutes',
            'error'    => $exception->getMessage(),
        ]);
    }

    /**
     * Move a job to the dead-letter table.
     *
     * Kept rather than deleted, with the exception attached. A queue that
     * silently drops what it cannot process is a queue nobody can debug, and
     * the failure is usually a data problem worth seeing.
     */
    public function bury(array $job, \Throwable $exception): void
    {
        $this->db->transaction(function (\PDO $pdo) use ($job, $exception): void {
            $pdo->prepare(
                'INSERT INTO failed_jobs (uid, queue, tenant_id, job_class, payload,
                                          exception, attempts, failed_at)
                 VALUES (:uid, :queue, :tenant_id, :job_class, :payload,
                         :exception, :attempts, NOW())'
            )->execute([
                ':uid'       => $job['uid'],
                ':queue'     => $job['queue'] ?? 'default',
                ':tenant_id' => $job['tenant_id'],
                ':job_class' => $job['job_class'],
                ':payload'   => $job['payload'],
                ':exception' => $exception::class . ': ' . $exception->getMessage()
                              . "\n" . $exception->getTraceAsString(),
                ':attempts'  => $job['attempts'],
            ]);

            $pdo->prepare('DELETE FROM jobs WHERE id = :id')->execute([':id' => $job['id']]);
        });

        $this->logger->error('Job buried after exhausting retries', [
            'job_uid' => $job['uid'],
            'class'   => $job['job_class'],
            'error'   => $exception->getMessage(),
        ]);
    }

    /**
     * Release reservations held by workers that died.
     *
     * Without this, one OOM kill leaves a job reserved forever and it silently
     * never runs again — the worst failure mode a queue has, because nothing
     * reports an error.
     */
    public function releaseStale(): int
    {
        $stmt = $this->db->write()->prepare(
            'UPDATE jobs
                SET reserved_at = NULL, reserved_by = NULL
              WHERE reserved_at IS NOT NULL
                AND reserved_at < DATE_SUB(NOW(), INTERVAL :minutes MINUTE)'
        );

        $stmt->execute([':minutes' => self::RESERVATION_TIMEOUT_MINUTES]);
        $released = $stmt->rowCount();

        if ($released > 0) {
            $this->logger->warning("Released {$released} stale job reservation(s)", [
                'timeout_minutes' => self::RESERVATION_TIMEOUT_MINUTES,
            ]);
        }

        return $released;
    }

    /** Put a buried job back on the queue. */
    public function retry(string $failedUid): bool
    {
        return $this->db->transaction(function (\PDO $pdo) use ($failedUid): bool {
            $stmt = $pdo->prepare('SELECT * FROM failed_jobs WHERE uid = :uid LIMIT 1');
            $stmt->execute([':uid' => $failedUid]);
            $failed = $stmt->fetch();

            if ($failed === false) {
                return false;
            }

            $pdo->prepare(
                'INSERT INTO jobs (uid, queue, tenant_id, job_class, payload, priority,
                                   attempts, max_attempts, available_at)
                 VALUES (:uid, :queue, :tenant_id, :job_class, :payload, 5, 0, 5, NOW())'
            )->execute([
                ':uid'       => Uid::generate(),
                ':queue'     => $failed['queue'],
                ':tenant_id' => $failed['tenant_id'],
                ':job_class' => $failed['job_class'],
                ':payload'   => $failed['payload'],
            ]);

            $pdo->prepare('UPDATE failed_jobs SET retried_at = NOW() WHERE id = :id')
                ->execute([':id' => $failed['id']]);

            return true;
        });
    }

    /** @return array<string,int> */
    public function stats(): array
    {
        $pdo = $this->db->read();

        return [
            'pending'  => (int) $pdo->query(
                'SELECT COUNT(*) FROM jobs WHERE reserved_at IS NULL AND available_at <= NOW()'
            )->fetchColumn(),
            'delayed'  => (int) $pdo->query(
                'SELECT COUNT(*) FROM jobs WHERE reserved_at IS NULL AND available_at > NOW()'
            )->fetchColumn(),
            'reserved' => (int) $pdo->query(
                'SELECT COUNT(*) FROM jobs WHERE reserved_at IS NOT NULL'
            )->fetchColumn(),
            'failed'   => (int) $pdo->query(
                'SELECT COUNT(*) FROM failed_jobs WHERE retried_at IS NULL'
            )->fetchColumn(),
        ];
    }
}
