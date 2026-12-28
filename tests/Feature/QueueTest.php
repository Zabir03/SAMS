<?php

declare(strict_types=1);

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * QUEUE WORKER
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * The claim that needs proving here is not "jobs get processed" — it is
 * "jobs get processed EXACTLY ONCE when two workers run at the same time".
 *
 * Cron fires the worker every minute. If a run takes seventy seconds, two
 * workers are alive together. Without SKIP LOCKED they select the same rows and
 * every job runs twice, which for an email queue means every parent gets two
 * absence alerts. So the central test spawns two real OS processes and counts.
 */

use App\Core\Application;
use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Queue\DatabaseQueue;
use App\Support\Uid;

return static function (TestRunner $t): void {

    Env::load(SAMS_ROOT . '/.env');
    Config::load(SAMS_ROOT . '/config');

    $db     = new Database(Config::get('database', []));
    $pdo    = $db->read();
    $logger = new Logger(SAMS_ROOT . '/storage/logs', 'test', 'test');
    $queue  = new DatabaseQueue($db, $logger);

    $console = 'php ' . escapeshellarg(SAMS_ROOT . '/app/Console/run.php');

    $call = static function (string $method, string $path, ?string $token = null,
                             array $body = [], array $query = []): Response {
        $app = new Application(SAMS_ROOT);
        $app->loadRoutes(SAMS_ROOT . '/routes/api.php');

        $headers = ['content-type' => 'application/json'];

        if ($token !== null) {
            $headers['authorization'] = 'Bearer ' . $token;
        }

        return $app->handle(Request::make($method, $path, $body, $query, $headers));
    };

    $login = static function (string $email) use ($call, $db): ?string {
        $db->write()->exec("DELETE FROM rate_limits WHERE bucket_key LIKE 'login:%'");

        return $call('POST', '/api/v1/auth/login', null, [
            'identifier' => $email,
            'password'   => 'Demo@Pass123',
        ])->decoded()['data']['access_token'] ?? null;
    };

    $adminToken = $login('admin@demoschool.test');

    if ($adminToken === null) {
        echo "\n  \033[33mSKIPPED: queue tests need the demo data.\033[0m\n";

        return;
    }

    $cleanup = static function () use ($db): void {
        $db->write()->exec("DELETE FROM jobs WHERE job_class LIKE 'test.%' OR queue = 'test'");
        $db->write()->exec("DELETE FROM failed_jobs WHERE job_class LIKE 'test.%' OR queue = 'test'");
    };

    $cleanup();

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Queue mechanics');

    $t->test('a pushed job is claimable, and claiming reserves it',
        function (TestRunner $t) use ($queue, $pdo, $cleanup): void {
            $cleanup();

            $uid = $queue->push('test.noop', ['n' => 1], 1, 'test');

            $claimed = $queue->claim(10, 'test');

            $t->assertCount(1, $claimed, 'The pushed job was not claimed');
            $t->assertSame($uid, $claimed[0]['uid']);

            $row = $pdo->query("SELECT reserved_at, attempts FROM jobs WHERE uid = '{$uid}'")->fetch();
            $t->assertNotNull($row['reserved_at'], 'The job was not reserved');
            $t->assertSame(1, (int) $row['attempts'], 'The attempt counter did not increment');

            // A second claim must not see it — that is the whole point.
            $t->assertCount(0, $queue->claim(10, 'test'),
                'A reserved job was handed out a second time');

            $cleanup();
        });

    $t->test('a delayed job is not claimed before its time',
        function (TestRunner $t) use ($queue, $cleanup): void {
            $cleanup();

            $queue->push('test.noop', [], 1, 'test', 3600);

            $t->assertCount(0, $queue->claim(10, 'test'),
                'A job scheduled for the future was claimed immediately');

            $cleanup();
        });

    $t->test('failure applies backoff, and exhausting attempts buries the job',
        function (TestRunner $t) use ($queue, $pdo, $cleanup): void {
            $cleanup();

            $uid = $queue->push('test.noop', [], 1, 'test');
            $job = $queue->claim(1, 'test')[0];

            $queue->fail($job, new RuntimeException('transient'));

            $row = $pdo->query("SELECT reserved_at, available_at FROM jobs WHERE uid = '{$uid}'")->fetch();
            $t->assertNull($row['reserved_at'], 'The reservation was not released for retry');
            $t->assertTrue(strtotime((string) $row['available_at']) > time(),
                'No backoff was applied — a failing job would spin');

            // Exhaust the attempts.
            $job['attempts'] = 5;
            $queue->bury($job, new RuntimeException('permanent'));

            $t->assertSame(0,
                (int) $pdo->query("SELECT COUNT(*) FROM jobs WHERE uid = '{$uid}'")->fetchColumn(),
                'The buried job is still on the queue');

            $failed = $pdo->query(
                "SELECT exception, attempts FROM failed_jobs WHERE uid = '{$uid}'"
            )->fetch();

            $t->assertTrue($failed !== false, 'The job was dropped instead of buried');
            $t->assertTrue(str_contains((string) $failed['exception'], 'permanent'),
                'The failure reason was not preserved');

            $cleanup();
        });

    $t->test('a stale reservation from a dead worker is released',
        function (TestRunner $t) use ($queue, $db, $pdo, $cleanup): void {
            // Without this, one OOM kill leaves a job reserved forever and it
            // silently never runs again — the worst queue failure mode, because
            // nothing reports an error.
            $cleanup();

            $uid = $queue->push('test.noop', [], 1, 'test');
            $queue->claim(1, 'test');

            $db->write()->exec(
                "UPDATE jobs SET reserved_at = DATE_SUB(NOW(), INTERVAL 60 MINUTE) WHERE uid = '{$uid}'"
            );

            $released = $queue->releaseStale();

            $t->assertTrue($released >= 1, 'The stale reservation was not released');
            $t->assertNull(
                $pdo->query("SELECT reserved_at FROM jobs WHERE uid = '{$uid}'")->fetchColumn() ?: null,
                'The job is still reserved by a worker that no longer exists'
            );

            $cleanup();
        });

    $t->test('a buried job can be retried', function (TestRunner $t) use ($queue, $pdo, $cleanup): void {
        $cleanup();

        $uid = $queue->push('test.noop', ['x' => 1], 1, 'test');
        $job = $queue->claim(1, 'test')[0];
        $job['attempts'] = 5;
        $queue->bury($job, new RuntimeException('boom'));

        $t->assertTrue($queue->retry($uid), 'retry() reported failure');

        $t->assertSame(1,
            (int) $pdo->query("SELECT COUNT(*) FROM jobs WHERE queue = 'test'")->fetchColumn(),
            'The retried job did not return to the queue');

        $cleanup();
    });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('CONCURRENCY — two workers, no job processed twice');

    $t->test('40 jobs across two parallel workers are each claimed exactly once',
        function (TestRunner $t) use ($db, $pdo, $queue, $cleanup): void {
            $cleanup();

            for ($i = 0; $i < 40; $i++) {
                $queue->push('test.concurrent', ['n' => $i], 1, 'test');
            }

            // The workers call the REAL DatabaseQueue::claim(). The first
            // version of this test embedded its own SELECT ... SKIP LOCKED in a
            // heredoc, which meant it proved MySQL works and proved nothing
            // about this application — removing SKIP LOCKED from DatabaseQueue
            // left the test green. A test that does not execute the code it
            // names is not a test of that code.
            $worker = <<<'PHP'
<?php
define('SAMS_ROOT', $argv[1]);
require SAMS_ROOT . '/app/Core/Autoloader.php';
$a = new App\Core\Autoloader();
$a->addNamespace('App', SAMS_ROOT . '/app');
$a->register();
require SAMS_ROOT . '/app/Support/helpers.php';

App\Core\Env::load(SAMS_ROOT . '/.env');
App\Core\Config::load(SAMS_ROOT . '/config');

$startAt = (float) $argv[2];

$db     = new App\Core\Database(App\Core\Config::get('database', []));
$logger = new App\Core\Logger(SAMS_ROOT . '/storage/logs', 'race', 'race');
$queue  = new App\Services\Queue\DatabaseQueue($db, $logger);

while (microtime(true) < $startAt) { usleep(200); }

$taken = [];

for ($round = 0; $round < 40; $round++) {
    $claimed = $queue->claim(3, 'test');

    if ($claimed === []) { break; }

    foreach ($claimed as $job) { $taken[] = $job['uid']; }

    usleep(1000);
}

echo implode(',', $taken);
PHP;

            $path = sys_get_temp_dir() . '/sams_queue_worker.php';
            file_put_contents($path, $worker);

            $startAt   = microtime(true) + 1.0;
            $arguments = escapeshellarg(SAMS_ROOT) . ' ' . escapeshellarg((string) $startAt);

            $one = popen("php {$path} {$arguments} 2>&1", 'r');
            $two = popen("php {$path} {$arguments} 2>&1", 'r');

            $takenOne = trim((string) stream_get_contents($one));
            $takenTwo = trim((string) stream_get_contents($two));

            pclose($one);
            pclose($two);
            @unlink($path);

            $listOne = array_values(array_filter(explode(',', $takenOne)));
            $listTwo = array_values(array_filter(explode(',', $takenTwo)));
            $all     = array_merge($listOne, $listTwo);

            $t->assertSame(40, count($all),
                sprintf('Expected 40 claims in total, got %d (A: %d, B: %d). Output: %s | %s',
                    count($all), count($listOne), count($listTwo),
                    substr($takenOne, 0, 120), substr($takenTwo, 0, 120)));

            $t->assertSame(count($all), count(array_unique($all)),
                'A job was claimed by BOTH workers — every queued email would be sent twice');

            $cleanup();
        });

    $t->test('claim() SKIPS rows another worker holds instead of blocking on them',
        function (TestRunner $t) use ($db, $queue, $cleanup): void {
            // THE TEST THE PREVIOUS ONE COULD NOT BE.
            //
            // Plain FOR UPDATE also prevents duplicates — it just BLOCKS the
            // second worker until the first commits. So an exactly-once
            // assertion cannot tell the two apart. What SKIP LOCKED actually
            // buys is that a busy worker never stalls another one, and on a
            // one-minute cron a stalled worker means runs piling up until the
            // 50-second innodb lock wait timeout fires.
            //
            // So: hold locks on some rows in an open transaction, then call the
            // real claim() with a 2-second lock timeout. With SKIP LOCKED it
            // returns the other rows immediately. Without it, it waits and
            // errors.
            $cleanup();

            for ($i = 0; $i < 6; $i++) {
                $queue->push('test.blocking', ['n' => $i], 1, 'test');
            }

            // A separate connection, standing in for another worker mid-claim.
            $other    = new Database(Config::get('database', []));
            $otherPdo = $other->write();

            // Lock three rows, ONE STATEMENT PER ROW, by primary key.
            //
            // Two earlier versions of this were flaky, and the reason is worth
            // recording. `SELECT ... LIMIT 3 FOR UPDATE` and even
            // `... WHERE id IN (a,b,c) FOR UPDATE` both locked ALL SIX rows,
            // so claim() correctly skipped everything and returned zero.
            //
            // InnoDB locks every row a statement EXAMINES, not every row it
            // returns. On a small table the optimizer picks a full scan, and a
            // full scan under FOR UPDATE locks the whole table. Single-row
            // primary-key lookups are the only shape that reliably locks
            // exactly what you named.
            //
            // Worth knowing beyond this test: any FOR UPDATE in application
            // code can lock far more than intended if the query cannot use a
            // selective index.
            $lockIds = array_column($otherPdo->query(
                "SELECT id FROM jobs WHERE queue = 'test' AND reserved_at IS NULL
                  ORDER BY id ASC LIMIT 3"
            )->fetchAll(), 'id');

            $otherPdo->beginTransaction();

            foreach ($lockIds as $lockId) {
                $otherPdo->query('SELECT id FROM jobs WHERE id = ' . (int) $lockId . ' FOR UPDATE')
                    ->fetchAll();
            }

            // Fail fast rather than hanging the suite for 50 seconds.
            $db->write()->exec('SET SESSION innodb_lock_wait_timeout = 2');

            $started = microtime(true);
            $error   = null;
            $claimed = [];

            try {
                $claimed = $queue->claim(10, 'test');
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }

            $elapsed = microtime(true) - $started;

            $otherPdo->rollBack();

            $t->assertNull($error,
                'claim() BLOCKED on rows another worker held instead of skipping them: ' . (string) $error);
            $t->assertTrue($elapsed < 2.0,
                sprintf('claim() took %.2fs — it waited on locked rows rather than skipping', $elapsed));
            $t->assertSame(3, count($claimed),
                'Expected the 3 unlocked jobs, got ' . count($claimed));

            $cleanup();
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('End to end: queue a report, run the worker, download it');

    $t->test('a large report is queued, generated by the CLI worker, and downloadable',
        function (TestRunner $t) use ($call, $adminToken, $db, $pdo, $console): void {
            $target = $pdo->query(
                "SELECT sec.uid AS section_uid, YEAR(r.attendance_date) AS y,
                        MONTH(r.attendance_date) AS m
                   FROM attendance_records r
                   JOIN students s ON s.id = r.student_id AND s.tenant_id = r.tenant_id
                   JOIN sections sec ON sec.id = s.section_id AND sec.tenant_id = s.tenant_id
                  WHERE r.tenant_id = 1 AND r.subject_id IS NULL
               GROUP BY sec.id, y, m ORDER BY COUNT(*) DESC LIMIT 1"
            )->fetch();

            // Force the async path.
            Env::set('REPORT_SYNC_ROW_LIMIT', '1');

            $queued = $call('GET', '/api/v1/reports/monthly-register', $adminToken, [], [
                'section_uid' => $target['section_uid'],
                'year'        => (string) $target['y'],
                'month'       => (string) $target['m'],
                'format'      => 'csv',
            ]);

            Env::set('REPORT_SYNC_ROW_LIMIT', '5000');

            $t->assertSame(202, $queued->status(), substr($queued->body(), 0, 200));
            $jobUid = $queued->decoded()['data']['job_uid'];

            // Downloading before it is ready must not 404 — the job exists, it
            // is simply not finished, and 409 tells the client to keep polling.
            $early = $call('GET', "/api/v1/reports/jobs/{$jobUid}/download", $adminToken);
            $t->assertSame(409, $early->status(),
                'Downloading an unfinished report should report a conflict, not a missing resource');

            // Run the real CLI worker.
            $output = shell_exec("{$console} queue:work --queue=reports --limit=5 2>&1");

            // Asserting on THIS job's outcome, not on the worker's total count.
            // The first version checked for '"processed":1' and broke the
            // moment a leftover job from an earlier run made it 2 — a test that
            // fails because of unrelated state teaches you to ignore red.
            $decoded = json_decode(
                (string) preg_replace('/^.*— /s', '', trim((string) $output)),
                true
            ) ?: [];

            $t->assertSame(0, (int) ($decoded['failed'] ?? -1),
                'The worker reported failures. Output: ' . trim((string) $output));
            $t->assertTrue((int) ($decoded['processed'] ?? 0) >= 1,
                'The worker processed nothing. Output: ' . trim((string) $output));

            $job = $pdo->query(
                "SELECT status, file_id, row_count, error_message FROM report_jobs WHERE uid = '{$jobUid}'"
            )->fetch();

            $t->assertSame('completed', $job['status'],
                'The job did not complete: ' . (string) $job['error_message']);
            $t->assertNotNull($job['file_id'], 'No file was filed against the job');

            // The file must exist OUTSIDE the web root.
            $file = $pdo->query(
                "SELECT storage_path, file_size, checksum_sha256 FROM file_storage WHERE id = {$job['file_id']}"
            )->fetch();

            $path = SAMS_ROOT . '/' . $file['storage_path'];
            $t->assertTrue(file_exists($path), 'The generated file is not on disk');
            $t->assertFalse(str_contains((string) $file['storage_path'], 'public/'),
                'The report was written inside the web root and is directly reachable');
            $t->assertSame(hash_file('sha256', $path), $file['checksum_sha256'],
                'The stored checksum does not match the file');

            // And now it downloads.
            $download = $call('GET', "/api/v1/reports/jobs/{$jobUid}/download", $adminToken);

            $t->assertSame(200, $download->status());
            $t->assertTrue(str_contains($download->headers()['Content-Disposition'] ?? '', 'attachment'));
            $t->assertSame('nosniff', $download->headers()['X-Content-Type-Options'] ?? null);
            $t->assertTrue(strlen($download->body()) > 50, 'The downloaded report is empty');

            // Cleanup — report_jobs before file_storage, or the composite FK
            // refuses the delete.
            $db->write()->exec("DELETE FROM report_jobs WHERE uid = '{$jobUid}'");
            $db->write()->exec("DELETE FROM file_storage WHERE id = {$job['file_id']}");
            @unlink($path);
        });

    $t->test('another school cannot download a completed report',
        function (TestRunner $t) use ($call, $login, $db, $pdo, $console): void {
            $target = $pdo->query(
                "SELECT sec.uid AS section_uid, YEAR(r.attendance_date) AS y,
                        MONTH(r.attendance_date) AS m
                   FROM attendance_records r
                   JOIN students s ON s.id = r.student_id AND s.tenant_id = r.tenant_id
                   JOIN sections sec ON sec.id = s.section_id AND sec.tenant_id = s.tenant_id
                  WHERE r.tenant_id = 1 AND r.subject_id IS NULL
               GROUP BY sec.id, y, m ORDER BY COUNT(*) DESC LIMIT 1"
            )->fetch();

            $adminToken = $login('admin@demoschool.test');

            Env::set('REPORT_SYNC_ROW_LIMIT', '1');
            $queued = $call('GET', '/api/v1/reports/monthly-register', $adminToken, [], [
                'section_uid' => $target['section_uid'],
                'year'        => (string) $target['y'],
                'month'       => (string) $target['m'],
                'format'      => 'csv',
            ]);
            Env::set('REPORT_SYNC_ROW_LIMIT', '5000');

            $jobUid = $queued->decoded()['data']['job_uid'];
            shell_exec("{$console} queue:work --queue=reports --limit=5 2>&1");

            $otherToken = $login('admin@stmarys.test');
            $response   = $call('GET', "/api/v1/reports/jobs/{$jobUid}/download", $otherToken);

            $t->assertSame(404, $response->status(),
                'CRITICAL: another school downloaded a completed report');

            $job = $pdo->query("SELECT file_id FROM report_jobs WHERE uid = '{$jobUid}'")->fetch();

            if ($job !== false && $job['file_id'] !== null) {
                $file = $pdo->query(
                    "SELECT storage_path FROM file_storage WHERE id = {$job['file_id']}"
                )->fetchColumn();

                @unlink(SAMS_ROOT . '/' . $file);

                // report_jobs must go FIRST: the composite FK
                // (tenant_id, file_id) -> file_storage is ON DELETE RESTRICT,
                // so deleting the file while a job still references it is
                // refused — correctly, since a job pointing at a vanished file
                // would be unexplainable.
                $db->write()->exec("DELETE FROM report_jobs WHERE uid = '{$jobUid}'");
                $db->write()->exec("DELETE FROM file_storage WHERE id = {$job['file_id']}");
            } else {
                $db->write()->exec("DELETE FROM report_jobs WHERE uid = '{$jobUid}'");
            }
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Email queue and the CLI');

    $t->test('queued mail is sent by the worker and marked sent',
        function (TestRunner $t) use ($db, $pdo, $console): void {
            $uid = Uid::generate();

            $db->write()->prepare(
                'INSERT INTO email_queue
                    (uid, tenant_id, to_email, to_name, subject, body_html, status, scheduled_at)
                 VALUES (:uid, 1, "parent@demoschool.test", "Test Parent",
                         "TEST: absence alert", "<p>Your child was marked absent.</p>",
                         "pending", NOW())'
            )->execute([':uid' => $uid]);

            $output = shell_exec("{$console} queue:email --limit=10 2>&1");

            $row = $pdo->query(
                "SELECT status, message_id, last_error FROM email_queue WHERE uid = '{$uid}'"
            )->fetch();

            $t->assertSame('sent', $row['status'],
                'The mail was not sent: ' . (string) $row['last_error'] . ' | ' . trim((string) $output));
            $t->assertNotNull($row['message_id'], 'No message id was recorded for tracing');

            $db->write()->exec("DELETE FROM email_queue WHERE uid = '{$uid}'");
        });

    $t->test('the default mail driver is `log`, never live SMTP',
        function (TestRunner $t) use ($console): void {
            // The failure this prevents: a developer restores a production dump
            // locally, runs the worker, and emails four hundred real parents.
            $output = (string) shell_exec("{$console} queue:email --limit=1 2>&1");

            $t->assertTrue(str_contains($output, '"driver":"log"'),
                'The default mail driver is not `log`: ' . trim($output));
        });

    $t->test('every CLI run writes a heartbeat row',
        function (TestRunner $t) use ($pdo, $console): void {
            // Silent cron failure is the most common invisible production bug
            // on shared hosting. A heartbeat turns "did it run?" into a query.
            shell_exec("{$console} queue:stats 2>&1");

            $run = $pdo->query(
                "SELECT status, duration_sec, memory_peak_kb, output_summary
                   FROM cron_runs WHERE command = 'queue:stats'
               ORDER BY id DESC LIMIT 1"
            )->fetch();

            $t->assertTrue($run !== false, 'No cron_runs row was written');
            $t->assertSame('success', $run['status']);
            $t->assertTrue((int) $run['memory_peak_kb'] > 0, 'Memory usage was not recorded');
        });

    $t->test('a second run is refused while the first holds the lock',
        function (TestRunner $t): void {
            // Cron fires every minute; a run that takes longer must not stack
            // up twenty PHP processes competing for memory on a shared host.
            $directory = SAMS_ROOT . '/storage/framework/locks';

            if (!is_dir($directory)) {
                mkdir($directory, 0755, true);
            }

            $lockFile = $directory . '/queue-stats.lock';
            $handle   = fopen($lockFile, 'c');
            flock($handle, LOCK_EX | LOCK_NB);

            $output = (string) shell_exec(
                'php ' . escapeshellarg(SAMS_ROOT . '/app/Console/run.php') . ' queue:stats 2>&1'
            );

            flock($handle, LOCK_UN);
            fclose($handle);

            $t->assertTrue(str_contains($output, 'already running'),
                'A second run started while the lock was held: ' . trim($output));
        });

    $cleanup();
};
