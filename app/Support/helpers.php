<?php

declare(strict_types=1);

use App\Core\Config;
use App\Core\Env;

/**
 * Escape for HTML output.
 *
 * Short name on purpose: it is used in every view, and a long name is a name
 * people skip. ENT_QUOTES covers both quote styles so it is safe inside an
 * attribute, and ENT_SUBSTITUTE means malformed UTF-8 becomes a replacement
 * character instead of an empty string — an empty string can silently break
 * out of an attribute.
 */
if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('config')) {
    function config(string $key, mixed $default = null): mixed
    {
        return Config::get($key, $default);
    }
}

if (!function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        return Env::get($key, $default);
    }
}

if (!function_exists('base_path')) {
    function base_path(string $path = ''): string
    {
        return rtrim(SAMS_ROOT . '/' . ltrim($path, '/'), '/');
    }
}

if (!function_exists('storage_path')) {
    function storage_path(string $path = ''): string
    {
        return base_path('storage/' . ltrim($path, '/'));
    }
}

/**
 * Cache-busted asset URL.
 *
 * Reads ASSET_BASE_URL so assets can move to a CDN with no code change, and
 * appends a content hash so a one-year browser cache is still safe.
 */
if (!function_exists('asset')) {
    function asset(string $path): string
    {
        $path = ltrim($path, '/');
        $base = rtrim((string) env('ASSET_BASE_URL', ''), '/');
        $file = base_path('public/' . $path);
        $hash = is_file($file) ? substr(md5_file($file) ?: '', 0, 8) : null;

        return ($base !== '' ? $base : '') . '/' . $path . ($hash !== null ? '?v=' . $hash : '');
    }
}

if (!function_exists('is_production')) {
    function is_production(): bool
    {
        return env('APP_ENV', 'production') === 'production';
    }
}
