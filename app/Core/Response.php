<?php

declare(strict_types=1);

namespace App\Core;

/**
 * An HTTP response, built up and sent once at the end of the request.
 *
 * Nothing in the application echoes directly. Everything returns a Response,
 * which means headers can still be added after a controller has produced its
 * body, and a test can inspect the result without output buffering.
 */
final class Response
{
    private array $headers = [];

    public function __construct(
        private string $body = '',
        private int $status = 200,
        array $headers = [],
    ) {
        foreach ($headers as $name => $value) {
            $this->header($name, $value);
        }
    }

    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        $body = json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return new self($body === false ? '{"success":false,"message":"Response encoding failed."}' : $body,
            $status, $headers + ['Content-Type' => 'application/json; charset=utf-8']);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function noContent(): self
    {
        return new self('', 204);
    }

    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    public function status(): int  { return $this->status; }
    public function body(): string { return $this->body; }
    public function headers(): array { return $this->headers; }

    /** Decoded body — for tests. */
    public function decoded(): mixed
    {
        return json_decode($this->body, true);
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);

            foreach ($this->headers as $name => $value) {
                header("{$name}: {$value}", true);
            }
        }

        echo $this->body;
    }
}
