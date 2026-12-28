<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Structured JSON-lines logger. One JSON object per line, so logs can be
 * grepped by hand today and shipped to a log service later without a rewrite.
 *
 * Every line carries the request_id, which is also returned to the client in
 * the X-Request-Id header. When a school reports "it broke at 10:42", that id
 * turns a search through a day of logs into a single grep.
 */
final class Logger
{
    public const DEBUG    = 'debug';
    public const INFO     = 'info';
    public const WARNING  = 'warning';
    public const ERROR    = 'error';
    public const CRITICAL = 'critical';

    private const REDACT = [
        'password', 'password_hash', 'current_password', 'new_password',
        'token', 'access_token', 'refresh_token', 'jwt', 'secret',
        'authorization', 'api_key', 'card', 'cvv', 'two_factor_secret',
    ];

    public function __construct(
        private readonly string $directory,
        private readonly string $requestId = '',
        private readonly string $channel = 'app',
    ) {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0755, true);
        }
    }

    public function debug(string $message, array $context = []): void    { $this->log(self::DEBUG, $message, $context); }
    public function info(string $message, array $context = []): void     { $this->log(self::INFO, $message, $context); }
    public function warning(string $message, array $context = []): void  { $this->log(self::WARNING, $message, $context); }
    public function error(string $message, array $context = []): void    { $this->log(self::ERROR, $message, $context); }
    public function critical(string $message, array $context = []): void { $this->log(self::CRITICAL, $message, $context); }

    public function log(string $level, string $message, array $context = []): void
    {
        $line = json_encode([
            'time'       => date('c'),
            'level'      => $level,
            'channel'    => $this->channel,
            'message'    => $message,
            'request_id' => $this->requestId,
            'context'    => $this->redact($context),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $file = $this->directory . '/' . $this->channel . '-' . date('Y-m-d') . '.log';

        // LOCK_EX so concurrent PHP-FPM workers never interleave half-lines.
        @file_put_contents($file, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    /**
     * Strip anything that looks like a credential before it reaches disk.
     *
     * Logs get emailed, pasted into tickets and shipped to third parties. A
     * password that reaches a log file has effectively been disclosed, so the
     * redaction happens here rather than relying on every caller to remember.
     */
    private function redact(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_array($value)) {
                $context[$key] = $this->redact($value);
                continue;
            }

            foreach (self::REDACT as $sensitive) {
                if (stripos((string) $key, $sensitive) !== false) {
                    $context[$key] = '[redacted]';
                    break;
                }
            }
        }

        return $context;
    }
}
