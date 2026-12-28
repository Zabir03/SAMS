<?php

declare(strict_types=1);

namespace App\Services\Queue;

use App\Contracts\MailerInterface;
use App\Core\Database;
use App\Core\Logger;

/**
 * Drains email_queue.
 *
 * Email has its own table rather than riding on `jobs`, because it needs
 * columns a generic queue does not have — recipient, subject, template,
 * message id — and because "how many mails are pending" is a question an
 * operator asks constantly and should not require decoding JSON payloads.
 *
 * Claiming uses the same FOR UPDATE SKIP LOCKED pattern. Double-sending an
 * absence alert to a parent is the single most visible bug this system could
 * have.
 */
final class EmailQueueWorker
{
    public function __construct(
        private readonly Database $db,
        private readonly MailerInterface $mailer,
        private readonly Logger $logger,
    ) {}

    /** @return array{sent:int,failed:int} */
    public function work(int $limit = 50): array
    {
        $messages = $this->claim($limit);

        if ($messages === []) {
            return ['sent' => 0, 'failed' => 0];
        }

        $sent   = 0;
        $failed = 0;

        foreach ($messages as $message) {
            try {
                $messageId = $this->mailer->send(
                    (string) $message['to_email'],
                    $message['to_name'],
                    (string) $message['subject'],
                    (string) $message['body_html'],
                    $message['body_text'],
                );

                $this->db->write()->prepare(
                    'UPDATE email_queue
                        SET status = "sent", sent_at = NOW(), message_id = :message_id,
                            last_error = NULL
                      WHERE id = :id'
                )->execute([':message_id' => $messageId, ':id' => $message['id']]);

                $sent++;
            } catch (\Throwable $e) {
                $this->handleFailure($message, $e);
                $failed++;
            }
        }

        $this->logger->info('Email queue processed', ['sent' => $sent, 'failed' => $failed]);

        return ['sent' => $sent, 'failed' => $failed];
    }

    private function claim(int $limit): array
    {
        return $this->db->transaction(function (\PDO $pdo) use ($limit): array {
            $select = $pdo->prepare(
                'SELECT id, uid, tenant_id, to_email, to_name, subject, body_html, body_text,
                        attempts, max_attempts
                   FROM email_queue
                  WHERE status = "pending"
                    AND reserved_at IS NULL
                    AND scheduled_at <= NOW()
               ORDER BY priority ASC, id ASC
                  LIMIT ' . (int) $limit . '
             FOR UPDATE SKIP LOCKED'
            );

            $select->execute();
            $messages = $select->fetchAll();

            if ($messages === []) {
                return [];
            }

            $reserve = $pdo->prepare(
                'UPDATE email_queue
                    SET reserved_at = NOW(), attempts = attempts + 1, status = "reserved"
                  WHERE id = :id'
            );

            foreach ($messages as $message) {
                $reserve->execute([':id' => $message['id']]);
            }

            return $messages;
        });
    }

    /**
     * Retry with backoff, then give up.
     *
     * A permanently failed mail is kept, not deleted. "The parent says they
     * never got the absence alert" is a question that needs an answer, and the
     * answer is in this table.
     */
    private function handleFailure(array $message, \Throwable $e): void
    {
        $attempts    = (int) $message['attempts'];
        $maxAttempts = (int) ($message['max_attempts'] ?: 5);

        if ($attempts >= $maxAttempts) {
            $this->db->write()->prepare(
                'UPDATE email_queue
                    SET status = "failed", reserved_at = NULL, last_error = :error
                  WHERE id = :id'
            )->execute([
                ':error' => mb_substr($e->getMessage(), 0, 500),
                ':id'    => $message['id'],
            ]);

            $this->logger->error('Email permanently failed', [
                'to'      => $message['to_email'],
                'subject' => $message['subject'],
                'error'   => $e->getMessage(),
            ]);

            return;
        }

        $delayMinutes = match ($attempts) {
            1       => 1,
            2       => 5,
            3       => 15,
            default => 60,
        };

        $this->db->write()->prepare(
            'UPDATE email_queue
                SET status = "pending", reserved_at = NULL, last_error = :error,
                    scheduled_at = DATE_ADD(NOW(), INTERVAL :delay MINUTE)
              WHERE id = :id'
        )->execute([
            ':error' => mb_substr($e->getMessage(), 0, 500),
            ':delay' => $delayMinutes,
            ':id'    => $message['id'],
        ]);
    }

    /**
     * Free messages stuck in `reserved` by a worker that died mid-send.
     *
     * NOTE the status name: the enum is ('pending','reserved','sent','failed',
     * 'cancelled'). The first version of this class wrote 'sending', which
     * MySQL truncated to '' and the whole command died with a 1265. Status
     * strings belong to the schema, not to whatever reads well in code.
     */
    public function releaseStale(int $minutes = 15): int
    {
        $stmt = $this->db->write()->prepare(
            'UPDATE email_queue
                SET status = "pending", reserved_at = NULL
              WHERE status = "reserved"
                AND reserved_at < DATE_SUB(NOW(), INTERVAL :minutes MINUTE)'
        );

        $stmt->execute([':minutes' => $minutes]);

        return $stmt->rowCount();
    }
}
