<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Contracts\MailerInterface;
use App\Core\Env;

/**
 * Real SMTP, when phpmailer/phpmailer is installed.
 *
 * Same pattern as the JWT signer and the PDF exporter: prefer the audited
 * library, degrade to something honest when it is absent. Hand-rolling SMTP is
 * possible but a poor trade — TLS negotiation, encoding, and header injection
 * are exactly the details a mature library has already got right.
 */
final class PhpMailerAdapter implements MailerInterface
{
    public static function isAvailable(): bool
    {
        return class_exists(\PHPMailer\PHPMailer\PHPMailer::class);
    }

    public function name(): string
    {
        return 'smtp';
    }

    public function send(string $toEmail, ?string $toName, string $subject,
                         string $bodyHtml, ?string $bodyText = null): string
    {
        if (!self::isAvailable()) {
            throw new \RuntimeException(
                'MAIL_DRIVER is smtp but phpmailer/phpmailer is not installed. '
                . 'Run: composer require phpmailer/phpmailer'
            );
        }

        $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);

        $mailer->isSMTP();
        $mailer->Host       = (string) Env::get('MAIL_HOST', '');
        $mailer->Port       = (int) Env::get('MAIL_PORT', 587);
        $mailer->SMTPAuth   = true;
        $mailer->Username   = (string) Env::get('MAIL_USERNAME', '');
        $mailer->Password   = (string) Env::get('MAIL_PASSWORD', '');
        $mailer->SMTPSecure = (string) Env::get('MAIL_ENCRYPTION', 'tls');
        $mailer->CharSet    = 'UTF-8';
        $mailer->Timeout    = 15;   // a hung SMTP server must not stall the queue

        $mailer->setFrom(
            (string) Env::get('MAIL_FROM_ADDRESS', 'noreply@example.com'),
            (string) Env::get('MAIL_FROM_NAME', 'SAMS')
        );

        // Newlines in an address are the classic header-injection vector.
        $mailer->addAddress(
            str_replace(["\r", "\n"], '', $toEmail),
            str_replace(["\r", "\n"], '', (string) $toName)
        );

        $mailer->isHTML(true);
        $mailer->Subject = str_replace(["\r", "\n"], ' ', $subject);
        $mailer->Body    = $bodyHtml;
        $mailer->AltBody = $bodyText ?? strip_tags($bodyHtml);

        $mailer->send();

        return $mailer->getLastMessageID() ?: '<unknown>';
    }
}
