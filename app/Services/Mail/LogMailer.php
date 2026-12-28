<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Contracts\MailerInterface;

/**
 * Writes mail to disk instead of sending it.
 *
 * THE DEFAULT DRIVER, deliberately. The failure mode this prevents is specific
 * and common: a developer restores a production database dump locally, runs the
 * queue worker to test something, and sends absence alerts to four hundred real
 * parents. Sending must be opt-in via MAIL_DRIVER=smtp, never the default.
 */
final class LogMailer implements MailerInterface
{
    public function __construct(private readonly string $directory) {}

    public function name(): string
    {
        return 'log';
    }

    public function send(string $toEmail, ?string $toName, string $subject,
                         string $bodyHtml, ?string $bodyText = null): string
    {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0755, true);
        }

        $messageId = sprintf('<%s@sams.local>', bin2hex(random_bytes(12)));

        $entry = sprintf(
            "──────────────────────────────────────────────\n"
            . "Date:       %s\nTo:         %s%s\nSubject:    %s\nMessage-Id: %s\n\n%s\n\n",
            date('c'),
            $toEmail,
            $toName !== null ? " ({$toName})" : '',
            $subject,
            $messageId,
            $bodyText ?? strip_tags($bodyHtml)
        );

        file_put_contents(
            $this->directory . '/mail-' . date('Y-m-d') . '.log',
            $entry,
            FILE_APPEND | LOCK_EX
        );

        return $messageId;
    }
}
