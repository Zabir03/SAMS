<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Sends one email.
 *
 * Two implementations ship: LogMailer (writes to disk, the default for local
 * and CI) and PhpMailerAdapter (real SMTP, used when phpmailer/phpmailer is
 * installed). Selection is by MAIL_DRIVER, and the default is `log` precisely
 * so a development machine cannot accidentally email 400 parents.
 */
interface MailerInterface
{
    /**
     * @return string A provider message id, for tracing a delivery complaint.
     * @throws \RuntimeException on a hard failure the queue should retry.
     */
    public function send(string $toEmail, ?string $toName, string $subject,
                         string $bodyHtml, ?string $bodyText = null): string;

    public function name(): string;
}
