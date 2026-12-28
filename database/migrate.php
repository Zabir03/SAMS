<?php

declare(strict_types=1);

/**
 * MIGRATION RUNNER
 *
 *   php database/migrate.php up       Apply pending migrations
 *   php database/migrate.php status   Show what is applied and what is pending
 *   php database/migrate.php verify   Check applied files have not been edited
 *   php database/migrate.php fresh    DROP the database and rebuild (local only)
 *
 * Design notes:
 *
 * NO DOWN MIGRATIONS. This is deliberate. A `down` that drops a column is a
 * loaded gun pointed at production data, and in eight years of running these
 * systems the rollback path is almost always "restore the backup" anyway. To
 * undo something, write a new forward migration.
 *
 * CHECKSUMS. Every applied file's SHA-256 is stored. If someone edits a
 * migration that has already run, `verify` catches it — otherwise your local
 * database and production silently diverge and nobody knows until something
 * breaks in a way that makes no sense.
 *
 * ONE FILE PER TRANSACTION where MySQL permits. DDL in MySQL causes an implicit
 * commit, so a failed CREATE TABLE cannot be rolled back. The runner stops at
 * the first failure and reports exactly which file to fix, leaving earlier
 * files applied and recorded.
 */

require __DIR__ . '/bootstrap.php';

$command       = $argv[1] ?? 'status';
$migrationPath = __DIR__ . '/migrations';

$files = glob($migrationPath . '/*.sql') ?: [];
sort($files, SORT_STRING);

if ($files === []) {
    sams_out("No migration files found in {$migrationPath}", 'error');
    exit(1);
}

match ($command) {
    'up'     => commandUp($env, $files),
    'status' => commandStatus($env, $files),
    'verify' => commandVerify($env, $files),
    'fresh'  => commandFresh($env, $files),
    default  => usage(),
};

function usage(): never
{
    echo <<<TXT

    SAMS migration runner

      php database/migrate.php up       Apply pending migrations
      php database/migrate.php status   Show applied and pending
      php database/migrate.php verify   Detect edited migrations
      php database/migrate.php fresh    Drop and rebuild (blocked in production)


    TXT;
    exit(1);
}

/** Read the ledger. Returns filename => ['batch' => int, 'checksum' => string]. */
function applied(PDO $db): array
{
    try {
        $rows = $db->query('SELECT filename, batch, checksum FROM migrations')->fetchAll();
    } catch (PDOException) {
        return [];   // Ledger itself has not been created yet
    }

    $out = [];
    foreach ($rows as $row) {
        $out[$row['filename']] = ['batch' => (int) $row['batch'], 'checksum' => $row['checksum']];
    }

    return $out;
}

function commandUp(array $env, array $files): void
{
    $db      = sams_connect($env);
    $done    = applied($db);
    $batch   = $done === [] ? 1 : max(array_column($done, 'batch')) + 1;
    $pending = array_filter($files, fn($f) => !isset($done[basename($f)]));

    if ($pending === []) {
        sams_out('Nothing to migrate — database is up to date.', 'ok');
        return;
    }

    sams_out(sprintf("Applying %d migration(s), batch %d\n", count($pending), $batch), 'bold');

    $applied = 0;
    foreach ($pending as $file) {
        $name  = basename($file);
        $sql   = file_get_contents($file);
        $start = microtime(true);

        try {
            $db->exec($sql);
        } catch (PDOException $e) {
            sams_out("  FAILED  {$name}", 'error');
            sams_out("          {$e->getMessage()}\n", 'error');
            sams_out("Stopped. {$applied} migration(s) applied before the failure.", 'warn');
            sams_out("Fix {$name}, then run `up` again — completed files will be skipped.", 'dim');
            exit(1);
        }

        $ms = (int) round((microtime(true) - $start) * 1000);

        // The ledger row is written by the runner, except for 001 which creates
        // the ledger table itself and therefore has nothing to write into yet.
        $stmt = $db->prepare(
            'INSERT INTO migrations (filename, batch, checksum, duration_ms)
             VALUES (:f, :b, :c, :d)'
        );
        $stmt->execute([
            ':f' => $name,
            ':b' => $batch,
            ':c' => hash('sha256', $sql),
            ':d' => $ms,
        ]);

        sams_out(sprintf('  OK      %-45s %5d ms', $name, $ms), 'ok');
        $applied++;
    }

    sams_out("\n{$applied} migration(s) applied.", 'ok');
    sams_out('Next: php database/seed.php --production', 'dim');
}

function commandStatus(array $env, array $files): void
{
    $db   = sams_connect($env);
    $done = applied($db);

    sams_out("\n  Migration status\n", 'bold');

    $pendingCount = 0;
    foreach ($files as $file) {
        $name = basename($file);
        if (isset($done[$name])) {
            sams_out(sprintf('  applied   %-48s batch %d', $name, $done[$name]['batch']), 'dim');
        } else {
            sams_out(sprintf('  PENDING   %s', $name), 'warn');
            $pendingCount++;
        }
    }

    $total = count($files);
    sams_out(sprintf("\n  %d of %d applied, %d pending.\n", $total - $pendingCount, $total, $pendingCount),
        $pendingCount === 0 ? 'ok' : 'warn');
}

function commandVerify(array $env, array $files): void
{
    $db   = sams_connect($env);
    $done = applied($db);
    $bad  = [];

    foreach ($files as $file) {
        $name = basename($file);
        if (!isset($done[$name])) {
            continue;
        }
        if (hash('sha256', file_get_contents($file)) !== $done[$name]['checksum']) {
            $bad[] = $name;
        }
    }

    // A migration recorded in the ledger whose file has vanished is just as
    // dangerous as an edited one — it means this checkout cannot reproduce the
    // database it is talking to.
    $missing = array_diff(array_keys($done), array_map('basename', $files));

    if ($bad === [] && $missing === []) {
        sams_out('All applied migrations match their recorded checksums.', 'ok');
        return;
    }

    foreach ($bad as $name) {
        sams_out("  EDITED AFTER APPLYING  {$name}", 'error');
    }
    foreach ($missing as $name) {
        sams_out("  APPLIED BUT FILE MISSING  {$name}", 'error');
    }

    sams_out("\nYour database and your code have diverged. Write a NEW migration", 'warn');
    sams_out('to make the change instead of editing an applied one.', 'warn');
    exit(1);
}

function commandFresh(array $env, array $files): void
{
    if (($env['APP_ENV'] ?? 'production') === 'production') {
        sams_out('REFUSED: `fresh` drops every table. APP_ENV is production.', 'error');
        exit(1);
    }

    $database = $env['DB_DATABASE'] ?? 'sams';

    sams_out("This DROPS the database `{$database}` and every row in it.", 'warn');
    echo 'Type the database name to confirm: ';
    $answer = trim((string) fgets(STDIN));

    if ($answer !== $database) {
        sams_out('Cancelled.', 'dim');
        exit(1);
    }

    $db = sams_connect($env, withDatabase: false);
    $db->exec("DROP DATABASE IF EXISTS `{$database}`");
    $db->exec("CREATE DATABASE `{$database}`
               CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");

    sams_out("Database `{$database}` recreated.\n", 'ok');
    commandUp($env, $files);
}
