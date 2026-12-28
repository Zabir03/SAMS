<?php

declare(strict_types=1);

namespace App\Core;

/**
 * .env reader.
 *
 * Values are held in a private static array and NEVER written to $_ENV,
 * getenv() or $_SERVER. That is deliberate: anything in the superglobals can
 * surface in a phpinfo() page, a debug dump, or a var_dump of $_SERVER inside
 * an error handler. One place to read secrets from, one place to audit.
 */
final class Env
{
    /** @var array<string,string> */
    private static array $values = [];
    private static bool $loaded = false;

    public static function load(string $path): void
    {
        if (self::$loaded) {
            return;
        }

        if (!is_file($path)) {
            throw new \RuntimeException(
                "No .env file at {$path}. Copy .env.example to .env and fill it in."
            );
        }

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key   = trim($key);
            $value = trim($value);

            // Strip a trailing inline comment, but not inside a quoted value.
            if ($value !== '' && $value[0] !== '"' && $value[0] !== "'" && str_contains($value, ' #')) {
                $value = trim(explode(' #', $value, 2)[0]);
            }

            if (strlen($value) > 1 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }

            self::$values[$key] = $value;
        }

        self::$loaded = true;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (!array_key_exists($key, self::$values)) {
            return $default;
        }

        return match (strtolower(self::$values[$key])) {
            'true', '(true)'   => true,
            'false', '(false)' => false,
            'null', '(null)'   => null,
            ''                 => $default,
            default            => self::$values[$key],
        };
    }

    /** For tests and CLI tooling only. */
    public static function set(string $key, string $value): void
    {
        self::$values[$key] = $value;
        self::$loaded = true;
    }
}
