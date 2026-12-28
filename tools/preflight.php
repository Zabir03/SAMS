<?php

declare(strict_types=1);

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * PREFLIGHT — run this on the host BEFORE deploying anything else.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Checks whether a host can actually run SAMS, and tells you exactly what will
 * break if it cannot. Run it two ways:
 *
 *   CLI:      php tools/preflight.php
 *   Browser:  upload to public/preflight.php and visit it, THEN DELETE IT.
 *
 * It reports version and extension requirements, the MySQL 8 features the
 * schema depends on, directory writability, and whether background work is
 * possible. Nothing here writes to the database beyond one temporary table.
 *
 * DELETE THIS FILE FROM public/ WHEN YOU ARE DONE. It discloses your PHP
 * version, extension list and database server version, which is a free
 * reconnaissance gift to anyone who finds it.
 */

$cli = PHP_SAPI === 'cli';

if (!$cli) {
    header('Content-Type: text/plain; charset=utf-8');
}

$root = dirname(__DIR__);

$results = [];
$fatal   = 0;
$warn    = 0;

function check(string $name, bool $ok, string $detail = '', bool $required = true): void
{
    global $results, $fatal, $warn;

    if ($ok) {
        $status = 'PASS';
    } elseif ($required) {
        $status = 'FAIL';
        $fatal++;
    } else {
        $status = 'WARN';
        $warn++;
    }

    $results[] = sprintf('  %-5s %-46s %s', $status, $name, $detail);
}

echo "\nSAMS preflight\n" . str_repeat('=', 78) . "\n\n";

// ── PHP ──────────────────────────────────────────────────────────────────
echo "PHP\n";

check('PHP >= 8.3', PHP_VERSION_ID >= 80300, 'found ' . PHP_VERSION);

foreach (['pdo_mysql', 'mbstring', 'json', 'openssl', 'fileinfo'] as $extension) {
    check("ext-{$extension}", extension_loaded($extension), '', true);
}

foreach (['zip' => 'Excel export', 'gd' => 'image handling', 'curl' => 'payment gateways'] as $extension => $why) {
    check("ext-{$extension}", extension_loaded($extension), "optional — {$why}", false);
}

check(
    'Argon2id password hashing',
    defined('PASSWORD_ARGON2ID'),
    defined('PASSWORD_ARGON2ID') ? '' : 'falls back to bcrypt (acceptable)',
    false
);

$memory = ini_get('memory_limit');
check('memory_limit >= 128M', memoryBytes($memory) >= 134217728 || $memory === '-1', "found {$memory}", false);

$upload = ini_get('upload_max_filesize');
check('upload_max_filesize >= 8M', memoryBytes($upload) >= 8388608, "found {$upload}", false);

// Background work needs one of these. Without any, queued reports and email
// never run and the product is missing a limb.
$canShell = function_exists('shell_exec') && !in_array('shell_exec', explodeIni('disable_functions'), true);
check('shell_exec / cron capability', $canShell, $canShell ? '' : 'no CLI — see "Hosts without cron" in DEPLOYMENT.md', false);

echo implode("\n", $results) . "\n\n";
$results = [];

// ── Filesystem ───────────────────────────────────────────────────────────
echo "Filesystem\n";

foreach (['storage/logs', 'storage/cache', 'storage/app', 'storage/framework'] as $directory) {
    $path = $root . '/' . $directory;

    if (!is_dir($path)) {
        @mkdir($path, 0755, true);
    }

    check("writable: {$directory}", is_dir($path) && is_writable($path));
}

check('.env present', is_file($root . '/.env'), is_file($root . '/.env') ? '' : 'copy .env.example to .env');

// The single most important deployment question.
$envPublic = is_file($root . '/public/.env') || is_file($root . '/public/../.env') && basename($root) === 'public';
check(
    '.env is OUTSIDE the document root',
    !is_file($root . '/public/.env'),
    'if .env is web-reachable, your database and JWT secret are public',
);

echo implode("\n", $results) . "\n\n";
$results = [];

// ── Database ─────────────────────────────────────────────────────────────
echo "Database\n";

$env = [];

if (is_file($root . '/.env')) {
    foreach (file($root . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);

        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $env[trim($key)] = trim($value, " \t\"'");
    }
}

$pdo = null;

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $env['DB_HOST'] ?? '127.0.0.1',
            $env['DB_PORT'] ?? '3306',
            $env['DB_DATABASE'] ?? ''),
        $env['DB_USERNAME'] ?? '',
        $env['DB_PASSWORD'] ?? '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    check('database connection', true);
} catch (Throwable $e) {
    check('database connection', false, $e->getMessage());
}

if ($pdo !== null) {
    $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    $isMaria = stripos($version, 'mariadb') !== false;

    check('MySQL 8.0+ (NOT MariaDB)', !$isMaria && version_compare($version, '8.0', '>='), $version);

    // Each of these is used by the schema. A missing one means migrations fail.
    check(
        'utf8mb4_0900_ai_ci collation',
        $pdo->query("SELECT COUNT(*) FROM information_schema.COLLATIONS
                      WHERE COLLATION_NAME = 'utf8mb4_0900_ai_ci'")->fetchColumn() > 0,
        'used by all 78 migrations'
    );

    check('CHECK constraints enforced', supportsCheck($pdo), 'used by 9 tables');
    check('STORED generated columns', supportsGenerated($pdo), 'duplicate-attendance prevention');
    check('SELECT ... FOR UPDATE SKIP LOCKED', supportsSkipLocked($pdo), 'queue claiming');
    check('INET6_ATON()', scalarWorks($pdo, "SELECT INET6_ATON('127.0.0.1')"), 'IP logging');
    check('JSON_EXTRACT()', scalarWorks($pdo, "SELECT JSON_EXTRACT('{\"a\":1}', '$.a')"), 'notification dedupe');

    $maxPacket = (int) $pdo->query("SELECT @@max_allowed_packet")->fetchColumn();
    check('max_allowed_packet >= 4M', $maxPacket >= 4194304,
        round($maxPacket / 1048576, 1) . 'M — bulk attendance inserts', false);
}

echo implode("\n", $results) . "\n\n";

// ── Verdict ──────────────────────────────────────────────────────────────
echo str_repeat('=', 78) . "\n";

if ($fatal === 0 && $warn === 0) {
    echo "READY. Every check passed.\n\n";
} elseif ($fatal === 0) {
    echo "READY WITH WARNINGS ({$warn}). Read them — some limit features rather than block them.\n\n";
} else {
    echo "NOT READY. {$fatal} blocking problem(s).\n\n";
    echo "A FAIL on the MySQL 8 rows means migrations will not run on this host.\n";
    echo "That is not something the application can work around: the schema uses\n";
    echo "CHECK constraints, STORED generated columns and SKIP LOCKED to make\n";
    echo "duplicate attendance and double-sent emails impossible. On a host\n";
    echo "without them those guarantees would have to become hopeful code.\n\n";
}

if (!$cli) {
    echo "DELETE THIS FILE from public/ now that you have run it.\n";
}

exit($fatal === 0 ? 0 : 1);

// ── helpers ──────────────────────────────────────────────────────────────

function memoryBytes(string $value): int
{
    $value = trim($value);

    if ($value === '' || $value === '-1') {
        return PHP_INT_MAX;
    }

    $unit   = strtolower($value[strlen($value) - 1]);
    $number = (int) $value;

    return match ($unit) {
        'g'     => $number * 1073741824,
        'm'     => $number * 1048576,
        'k'     => $number * 1024,
        default => $number,
    };
}

/** @return string[] */
function explodeIni(string $key): array
{
    return array_map('trim', explode(',', (string) ini_get($key)));
}

function scalarWorks(PDO $pdo, string $sql): bool
{
    try {
        $pdo->query($sql)->fetchColumn();

        return true;
    } catch (Throwable) {
        return false;
    }
}

/** MariaDB parses CHECK but older versions ignore it; this proves enforcement. */
function supportsCheck(PDO $pdo): bool
{
    try {
        $pdo->exec('DROP TEMPORARY TABLE IF EXISTS sams_preflight_check');
        $pdo->exec('CREATE TEMPORARY TABLE sams_preflight_check (n INT, CHECK (n > 5))');

        try {
            $pdo->exec('INSERT INTO sams_preflight_check (n) VALUES (1)');
            $enforced = false;   // accepted a row it should have rejected
        } catch (Throwable) {
            $enforced = true;
        }

        $pdo->exec('DROP TEMPORARY TABLE IF EXISTS sams_preflight_check');

        return $enforced;
    } catch (Throwable) {
        return false;
    }
}

function supportsGenerated(PDO $pdo): bool
{
    try {
        $pdo->exec('DROP TEMPORARY TABLE IF EXISTS sams_preflight_gen');
        $pdo->exec(
            'CREATE TEMPORARY TABLE sams_preflight_gen (
                a INT NULL,
                b INT GENERATED ALWAYS AS (IFNULL(a, 0)) STORED
            )'
        );
        $pdo->exec('DROP TEMPORARY TABLE IF EXISTS sams_preflight_gen');

        return true;
    } catch (Throwable) {
        return false;
    }
}

function supportsSkipLocked(PDO $pdo): bool
{
    try {
        $pdo->exec('DROP TEMPORARY TABLE IF EXISTS sams_preflight_lock');
        $pdo->exec('CREATE TEMPORARY TABLE sams_preflight_lock (id INT PRIMARY KEY)');
        $pdo->query('SELECT id FROM sams_preflight_lock FOR UPDATE SKIP LOCKED')->fetchAll();
        $pdo->exec('DROP TEMPORARY TABLE IF EXISTS sams_preflight_lock');

        return true;
    } catch (Throwable) {
        return false;
    }
}
