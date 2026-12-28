<?php

declare(strict_types=1);

namespace App\Core;

use App\Support\Uid;

/**
 * An immutable snapshot of the incoming HTTP request.
 *
 * Built once from the superglobals; nothing downstream reads $_GET, $_POST or
 * $_SERVER directly. That single rule is what makes the application testable —
 * a test constructs a Request instead of mutating globals — and it removes the
 * class of bug where one component modifies a superglobal another depends on.
 */
final class Request
{
    private array $attributes = [];

    private function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $body,
        public readonly array $headers,
        public readonly array $files,
        public readonly string $ip,
        public readonly string $userAgent,
        public readonly string $requestId,
        public readonly string $rawBody,
    ) {}

    public static function capture(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $path   = '/' . trim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '', '/');
        $raw    = file_get_contents('php://input') ?: '';

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $key => $name) {
            if (isset($_SERVER[$key])) {
                $headers[$name] = $_SERVER[$key];
            }
        }

        $body = $_POST;
        $type = $headers['content-type'] ?? '';

        if (str_contains($type, 'application/json') && $raw !== '') {
            $decoded = json_decode($raw, true);
            $body    = is_array($decoded) ? $decoded : [];
        }

        return new self(
            method:    $method,
            path:      $path,
            query:     $_GET,
            body:      $body,
            headers:   $headers,
            files:     $_FILES,
            ip:        self::resolveIp($_SERVER),
            userAgent: substr((string) ($headers['user-agent'] ?? ''), 0, 255),
            requestId: Uid::generate(),
            rawBody:   $raw,
        );
    }

    /** For tests: build a request without touching globals. */
    public static function make(string $method, string $path, array $body = [],
                                array $query = [], array $headers = []): self
    {
        return new self(
            strtoupper($method), '/' . trim($path, '/'), $query, $body, $headers, [],
            '127.0.0.1', 'test', Uid::generate(), json_encode($body) ?: ''
        );
    }

    /**
     * Resolve the client IP.
     *
     * X-Forwarded-For is TRUSTED ONLY when the request came from a configured
     * proxy. Trusting it unconditionally lets anyone spoof their IP with a
     * header, which would defeat both rate limiting and the audit log — the two
     * places where knowing the real IP actually matters.
     */
    private static function resolveIp(array $server): string
    {
        $remote  = $server['REMOTE_ADDR'] ?? '0.0.0.0';
        $trusted = array_filter(array_map('trim', explode(',', (string) Env::get('TRUSTED_PROXIES', ''))));

        if ($trusted === [] || !in_array($remote, $trusted, true)) {
            return $remote;
        }

        $forwarded = $server['HTTP_X_FORWARDED_FOR'] ?? '';
        $first     = trim(explode(',', $forwarded)[0] ?? '');

        return filter_var($first, FILTER_VALIDATE_IP) ? $first : $remote;
    }

    /** Body value, falling back to query. */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->body) || array_key_exists($key, $this->query);
    }

    public function all(): array
    {
        return array_merge($this->query, $this->body);
    }

    /**
     * Only the listed keys.
     *
     * Controllers use this before handing data to a service, so an unexpected
     * field in the body cannot travel any further into the application.
     */
    public function only(string ...$keys): array
    {
        return array_intersect_key($this->all(), array_flip($keys));
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function bearerToken(): ?string
    {
        $header = $this->header('authorization', '');

        return preg_match('/^Bearer\s+(\S+)$/i', (string) $header, $matches) ? $matches[1] : null;
    }

    public function isJson(): bool
    {
        return str_contains((string) $this->header('content-type', ''), 'application/json');
    }

    public function expectsJson(): bool
    {
        return $this->isJson()
            || str_starts_with($this->path, '/api/')
            || str_contains((string) $this->header('accept', ''), 'application/json');
    }

    public function page(): int
    {
        return max(1, (int) $this->query('page', 1));
    }

    public function perPage(int $default = 20): int
    {
        return max(1, min(100, (int) $this->query('per_page', $default)));
    }

    /** Route parameters and middleware-derived values live here. */
    public function setAttribute(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    public function route(string $key, mixed $default = null): mixed
    {
        return $this->attributes['route'][$key] ?? $default;
    }
}
