<?php

declare(strict_types=1);

namespace App\Core;

/**
 * PSR-4 autoloader that does not need Composer.
 *
 * Composer remains the intended path (composer.json declares the same mapping).
 * This exists because the foundation has ZERO runtime package dependencies, and
 * on a shared host where SSH is unavailable — or where an operator uploads via
 * File Manager and forgets vendor/ — the application should still boot rather
 * than white-screen. If vendor/autoload.php exists, index.php prefers it.
 */
final class Autoloader
{
    /** @var array<string,string> namespace prefix => base directory */
    private array $prefixes = [];

    public function addNamespace(string $prefix, string $baseDir): void
    {
        $this->prefixes[trim($prefix, '\\') . '\\'] = rtrim($baseDir, '/') . '/';
    }

    public function register(): void
    {
        spl_autoload_register([$this, 'load']);
    }

    private function load(string $class): void
    {
        foreach ($this->prefixes as $prefix => $baseDir) {
            if (!str_starts_with($class, $prefix)) {
                continue;
            }

            $file = $baseDir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            if (is_file($file)) {
                require $file;
                return;
            }
        }
    }
}
