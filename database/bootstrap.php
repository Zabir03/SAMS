<?php

declare(strict_types=1);

/**
 * Minimal CLI bootstrap for the migration and seeder runners.
 *
 * Deliberately has NO Composer dependency: migrations must be runnable on a
 * fresh Hostinger account before `composer install` has been run, and the
 * chicken-and-egg of "you need vendor/ to create the database that vendor/
 * needs" is a bad first experience. It parses .env itself and uses PDO, which
 * is built into PHP.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("This script is CLI-only.\n");
}

if (PHP_VERSION_ID < 80300) {
    exit("SAMS requires PHP 8.3 or newer. You are running " . PHP_VERSION . ".\n");
}

define('SAMS_ROOT', dirname(__DIR__));

/**
 * Read .env into an array. Not a full dotenv implementation — it handles
 * KEY=value, quotes, comments and blank lines, which is all our .env uses.
 *
 * @return array<string,string>
 */
function sams_load_env(string $path): array
{
    if (!is_file($path)) {
        exit("ERROR: no .env found at {$path}\n       Copy .env.example to .env and fill it in.\n");
    }

    $env = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (!str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $key   = trim($key);
        $value = trim($value);

        // Strip matching surrounding quotes
        if (strlen($value) > 1
            && ($value[0] === '"' || $value[0] === "'")
            && $value[-1] === $value[0]) {
            $value = substr($value, 1, -1);
        }

        $env[$key] = $value;
    }

    return $env;
}

/** Open a PDO connection with the settings this application requires. */
function sams_connect(array $env, bool $withDatabase = true): PDO
{
    $host    = $env['DB_HOST']     ?? '127.0.0.1';
    $port    = $env['DB_PORT']     ?? '3306';
    $charset = $env['DB_CHARSET']  ?? 'utf8mb4';

    $dsn = "mysql:host={$host};port={$port};charset={$charset}";
    if ($withDatabase) {
        $dsn .= ';dbname=' . ($env['DB_DATABASE'] ?? 'sams');
    }

    try {
        return new PDO($dsn, $env['DB_USERNAME'] ?? 'root', $env['DB_PASSWORD'] ?? '', [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // Real prepared statements, not client-side string interpolation.
            // This is the setting that makes SQL injection structurally
            // impossible rather than merely unlikely.
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);
    } catch (PDOException $e) {
        exit("ERROR: cannot connect to MySQL.\n       {$e->getMessage()}\n");
    }
}

/** Coloured CLI output, degrading gracefully when the terminal has no colour. */
function sams_out(string $message, string $style = ''): void
{
    static $colours = [
        'ok'    => "\033[32m",
        'warn'  => "\033[33m",
        'error' => "\033[31m",
        'info'  => "\033[36m",
        'dim'   => "\033[90m",
        'bold'  => "\033[1m",
    ];

    $supportsColour = (PHP_OS_FAMILY !== 'Windows' || getenv('ANSICON') !== false)
        && function_exists('posix_isatty')
        && @posix_isatty(STDOUT);

    if ($style !== '' && $supportsColour && isset($colours[$style])) {
        echo $colours[$style] . $message . "\033[0m\n";
    } else {
        echo $message . "\n";
    }
}

$env = sams_load_env(SAMS_ROOT . '/.env');
