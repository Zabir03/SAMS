<?php

declare(strict_types=1);

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * CLI ENTRY POINT — the single command cron calls.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 *   php app/Console/run.php queue:work [--limit=25] [--queue=default]
 *   php app/Console/run.php queue:email [--limit=50]
 *   php app/Console/run.php queue:stats
 *   php app/Console/run.php queue:retry <failed-job-uid>
 *   php app/Console/run.php queue:release-stale
 *
 * Three properties every command here has, because cron on shared hosting is
 * unreliable in specific ways:
 *
 *   LOCKED    — flock() per command. Cron fires every minute; if a run takes
 *               seventy seconds the next one exits immediately rather than
 *               piling up. (SKIP LOCKED already prevents double-processing;
 *               this prevents twenty PHP processes competing for memory.)
 *
 *   RECORDED  — every run writes a cron_runs row. SILENT CRON FAILURE is the
 *               most common invisible production bug on shared hosting: the
 *               job stops firing, nothing errors, and nobody notices until a
 *               month of absence alerts never went out. A heartbeat turns that
 *               into an answerable question.
 *
 *   IDEMPOTENT — every command is safe to run twice.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("This script is CLI-only.\n");
}

define('SAMS_ROOT', dirname(__DIR__, 2));

require SAMS_ROOT . '/app/Core/Autoloader.php';

$autoloader = new App\Core\Autoloader();
$autoloader->addNamespace('App', SAMS_ROOT . '/app');
$autoloader->register();

require SAMS_ROOT . '/app/Support/helpers.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\Logger;
use App\Services\Mail\LogMailer;
use App\Services\Mail\PhpMailerAdapter;
use App\Services\Queue\DatabaseQueue;
use App\Services\Queue\EmailQueueWorker;
use App\Services\Queue\Handlers\GenerateReportHandler;

Env::load(SAMS_ROOT . '/.env');
Config::load(SAMS_ROOT . '/config');

date_default_timezone_set((string) Env::get('APP_TIMEZONE', 'UTC'));

$command   = $argv[1] ?? 'help';
$options   = parseOptions(array_slice($argv, 2));
$startedAt = microtime(true);

$db     = new Database(Config::get('database', []));
$logger = new Logger(SAMS_ROOT . '/storage/logs', bin2hex(random_bytes(8)), 'console');

/** Map job_class strings to handlers. Unknown classes are buried, not guessed. */
$handlers = [
    'report.generate' => static fn(): GenerateReportHandler => new GenerateReportHandler($db, $logger),
];

$lock = acquireLock($command);

if ($lock === null) {
    // Not an error. The previous run is still going, which is exactly what the
    // lock is for.
    echo "[{$command}] already running, exiting.\n";
    exit(0);
}

$runId = recordRunStart($db, $command);

try {
    $result = match ($command) {
        'queue:work'          => commandWork($db, $logger, $handlers, (int) ($options['limit'] ?? 25),
                                             (string) ($options['queue'] ?? 'default')),
        'queue:email'         => commandEmail($db, $logger, (int) ($options['limit'] ?? 50)),
        'queue:stats'         => commandStats($db, $logger),
        'queue:retry'         => commandRetry($db, $logger, $argv[2] ?? ''),
        'queue:release-stale' => commandReleaseStale($db, $logger),
        default               => usage(),
    };

    recordRunEnd($db, $runId, 'success', $result, $startedAt);

    printf(
        "[%s] done in %.2fs — %s\n",
        $command,
        microtime(true) - $startedAt,
        json_encode($result)
    );

    exit(0);
} catch (Throwable $e) {
    $logger->critical('Console command failed', [
        'command' => $command,
        'error'   => $e->getMessage(),
        'file'    => $e->getFile() . ':' . $e->getLine(),
    ]);

    recordRunEnd($db, $runId, 'failed', ['error' => $e->getMessage()], $startedAt, $e->getMessage());

    fwrite(STDERR, "[{$command}] FAILED: {$e->getMessage()}\n");
    exit(1);
} finally {
    releaseLock($lock);
}

// ─────────────────────────────────────────────────────────────────────────
// Commands
// ─────────────────────────────────────────────────────────────────────────

function commandWork(Database $db, Logger $logger, array $handlers, int $limit, string $queue): array
{
    $jobs      = new DatabaseQueue($db, $logger);
    $released  = $jobs->releaseStale();
    $claimed   = $jobs->claim($limit, $queue);
    $processed = 0;
    $failed    = 0;

    foreach ($claimed as $job) {
        $class = (string) $job['job_class'];

        if (!isset($handlers[$class])) {
            // An unknown job class means a deploy removed a handler while jobs
            // were still queued. Burying it keeps the payload for inspection
            // instead of retrying forever against a handler that is gone.
            $jobs->bury($job, new RuntimeException("No handler registered for '{$class}'"));
            $failed++;
            continue;
        }

        try {
            $payload = json_decode((string) $job['payload'], true) ?: [];

            ($handlers[$class])()->handle(
                $payload,
                $job['tenant_id'] === null ? null : (int) $job['tenant_id']
            );

            $jobs->complete((int) $job['id']);
            $processed++;
        } catch (Throwable $e) {
            $jobs->fail($job, $e);
            $failed++;
        }
    }

    return ['claimed' => count($claimed), 'processed' => $processed,
            'failed' => $failed, 'stale_released' => $released];
}

function commandEmail(Database $db, Logger $logger, int $limit): array
{
    $driver = (string) Env::get('MAIL_DRIVER', 'log');

    // Default is `log`, and that default matters: a developer who restores a
    // production dump locally and runs the worker must not email 400 parents.
    $mailer = $driver === 'smtp' && PhpMailerAdapter::isAvailable()
        ? new PhpMailerAdapter()
        : new LogMailer(SAMS_ROOT . '/storage/logs');

    if ($driver === 'smtp' && !PhpMailerAdapter::isAvailable()) {
        $logger->warning('MAIL_DRIVER=smtp but phpmailer is not installed — falling back to log');
    }

    $worker   = new EmailQueueWorker($db, $mailer, $logger);
    $released = $worker->releaseStale();
    $result   = $worker->work($limit);

    return $result + ['driver' => $mailer->name(), 'stale_released' => $released];
}

function commandStats(Database $db, Logger $logger): array
{
    $stats = (new DatabaseQueue($db, $logger))->stats();

    $emails = $db->read()->query(
        "SELECT status, COUNT(*) AS n FROM email_queue GROUP BY status"
    )->fetchAll();

    foreach ($emails as $row) {
        $stats['email_' . $row['status']] = (int) $row['n'];
    }

    foreach ($stats as $key => $value) {
        printf("  %-18s %s\n", $key, $value);
    }

    return $stats;
}

function commandRetry(Database $db, Logger $logger, string $uid): array
{
    if ($uid === '' || str_starts_with($uid, '--')) {
        throw new InvalidArgumentException('Usage: queue:retry <failed-job-uid>');
    }

    $ok = (new DatabaseQueue($db, $logger))->retry($uid);

    return ['retried' => $ok, 'uid' => $uid];
}

function commandReleaseStale(Database $db, Logger $logger): array
{
    $queue = new DatabaseQueue($db, $logger);
    $mail  = new EmailQueueWorker($db, new LogMailer(SAMS_ROOT . '/storage/logs'), $logger);

    return ['jobs_released' => $queue->releaseStale(), 'emails_released' => $mail->releaseStale()];
}

function usage(): never
{
    echo <<<TXT

    SAMS console

      queue:work [--limit=25] [--queue=default]   Process queued jobs
      queue:email [--limit=50]                    Send queued email
      queue:stats                                 Show queue depths
      queue:retry <failed-job-uid>                Requeue a buried job
      queue:release-stale                         Free reservations from dead workers

    Suggested cron:
      * * * * *  php {SAMS_ROOT}/app/Console/run.php queue:work  >> /dev/null 2>&1
      * * * * *  php {SAMS_ROOT}/app/Console/run.php queue:email >> /dev/null 2>&1


    TXT;
    exit(1);
}

// ─────────────────────────────────────────────────────────────────────────
// Infrastructure
// ─────────────────────────────────────────────────────────────────────────

/** @return array<string,string> */
function parseOptions(array $arguments): array
{
    $options = [];

    foreach ($arguments as $argument) {
        if (preg_match('/^--([\w-]+)(?:=(.*))?$/', $argument, $matches)) {
            $options[$matches[1]] = $matches[2] ?? '1';
        }
    }

    return $options;
}

/** @return resource|null */
function acquireLock(string $command)
{
    $directory = SAMS_ROOT . '/storage/framework/locks';

    if (!is_dir($directory)) {
        @mkdir($directory, 0755, true);
    }

    $handle = fopen($directory . '/' . preg_replace('/[^a-z0-9]+/i', '-', $command) . '.lock', 'c');

    if ($handle === false) {
        return null;
    }

    // Non-blocking: if another run holds the lock we leave immediately rather
    // than queueing up a minute's worth of PHP processes behind it.
    if (!flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);

        return null;
    }

    return $handle;
}

function releaseLock($handle): void
{
    if (is_resource($handle)) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function recordRunStart(Database $db, string $command): int
{
    $db->write()->prepare(
        'INSERT INTO cron_runs (command, status, started_at, host)
         VALUES (:command, "running", NOW(), :host)'
    )->execute([':command' => $command, ':host' => gethostname() ?: 'unknown']);

    return (int) $db->write()->lastInsertId();
}

function recordRunEnd(Database $db, int $runId, string $status, array $result,
                      float $startedAt, ?string $error = null): void
{
    $db->write()->prepare(
        'UPDATE cron_runs
            SET status = :status, finished_at = NOW(),
                duration_sec = :duration, exit_code = :exit_code,
                items_processed = :processed, items_failed = :failed,
                output_summary = :summary, error_message = :error,
                memory_peak_kb = :memory
          WHERE id = :id'
    )->execute([
        ':status'    => $status,
        ':duration'  => (int) round(microtime(true) - $startedAt),
        ':exit_code' => $status === 'success' ? 0 : 1,
        ':processed' => (int) ($result['processed'] ?? $result['sent'] ?? 0),
        ':failed'    => (int) ($result['failed'] ?? 0),
        ':summary'   => mb_substr(json_encode($result) ?: '', 0, 500),
        ':error'     => $error === null ? null : mb_substr($error, 0, 500),
        ':memory'    => (int) round(memory_get_peak_usage(true) / 1024),
        ':id'        => $runId,
    ]);
}
