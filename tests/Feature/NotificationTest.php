<?php

declare(strict_types=1);

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * NOTIFICATIONS — the first feature a parent actually experiences.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * What matters here is not that rows appear. It is:
 *
 *   * the RIGHT person is told, and nobody else
 *   * a silenced preference is genuinely silent
 *   * nothing is SENT during a web request
 *   * a rolled-back register leaves no alert behind
 */

use App\Core\Application;
use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Notification\NotificationDispatcher;

return static function (TestRunner $t): void {

    Env::load(SAMS_ROOT . '/.env');
    Config::load(SAMS_ROOT . '/config');

    $db     = new Database(Config::get('database', []));
    $pdo    = $db->read();
    $logger = new Logger(SAMS_ROOT . '/storage/logs', 'test', 'test');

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

    $adminToken   = $login('admin@demoschool.test');
    $parentToken  = $login('parent1@demoschool.test');
    $facultyToken = $login('faculty1@demoschool.test');

    if ($adminToken === null) {
        echo "\n  \033[33mSKIPPED: notification tests need the demo data.\033[0m\n";

        return;
    }

    $parentUserId = (int) $pdo->query(
        "SELECT id FROM users WHERE email = 'parent1@demoschool.test'"
    )->fetchColumn();

    $child = $pdo->query(
        "SELECT s.id, s.uid, s.section_id, c.uid AS class_uid, sec.uid AS section_uid
           FROM students s
           JOIN parent_students ps ON ps.student_id = s.id
           JOIN guardians g ON g.id = ps.guardian_id
           JOIN users u ON u.id = g.user_id
           JOIN sections sec ON sec.id = s.section_id
           JOIN classes c ON c.id = sec.class_id
          WHERE u.email = 'parent1@demoschool.test' LIMIT 1"
    )->fetch();

    $clean = static function () use ($db): void {
        $db->write()->exec("DELETE FROM notifications WHERE title LIKE 'TEST%' OR type LIKE '%'");

        // ALL statuses, not just pending.
        //
        // The first version deleted `status = 'pending'` only. A mutation run
        // that flipped queued mail to 'sent' left rows behind, and the next
        // clean run then failed with "5 messages for one absence" — a test
        // reporting a bug that had already been reverted. A cleanup that only
        // removes the rows you expect is not a cleanup.
        $db->write()->exec("DELETE FROM email_queue WHERE tenant_id = 1");
        $db->write()->exec("DELETE FROM notification_preferences WHERE tenant_id = 1");
    };

    $clean();

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Dispatcher');

    $t->test('an unknown notification type is refused loudly',
        function (TestRunner $t) use ($db, $logger, $parentUserId): void {
            // A silent unknown type means notifications nobody reads and
            // preferences that cannot exist, because a preference can only be
            // set for a type the system knows about.
            $dispatcher = new NotificationDispatcher($db, $logger);

            $t->assertThrows(InvalidArgumentException::class,
                static fn() => $dispatcher->send(1, $parentUserId, 'attendance.absnet',
                    'Typo', 'body'));
        });

    $t->test('sending writes an in-app row and QUEUES the email — never sends it',
        function (TestRunner $t) use ($db, $pdo, $logger, $parentUserId, $clean): void {
            $clean();

            $before = (int) $pdo->query(
                "SELECT COUNT(*) FROM email_queue WHERE status = 'sent'"
            )->fetchColumn();

            (new NotificationDispatcher($db, $logger))->send(
                1, $parentUserId, 'attendance.absent', 'TEST alert',
                'Body text', '/attendance', ['x' => 1], 'parent1@demoschool.test', 'Parent'
            );

            $notification = $pdo->query(
                "SELECT type, priority, action_url, data FROM notifications
                  WHERE user_id = {$parentUserId} AND title = 'TEST alert' LIMIT 1"
            )->fetch();

            $t->assertTrue($notification !== false, 'No in-app notification was written');
            $t->assertSame('high', $notification['priority'],
                'An absence alert should be high priority');

            $queued = $pdo->query(
                "SELECT status, priority FROM email_queue
                  WHERE to_email = 'parent1@demoschool.test' AND subject = 'TEST alert' LIMIT 1"
            )->fetch();

            $t->assertTrue($queued !== false, 'No email was queued');
            $t->assertSame('pending', $queued['status'],
                'The email was not left pending — something tried to send during a request');

            $after = (int) $pdo->query(
                "SELECT COUNT(*) FROM email_queue WHERE status = 'sent'"
            )->fetchColumn();

            $t->assertSame($before, $after,
                'A mail was SENT during the request. A dead SMTP server would stall the caller.');

            $clean();
        });

    $t->test('a silenced preference is genuinely silent',
        function (TestRunner $t) use ($db, $pdo, $logger, $parentUserId, $clean): void {
            $clean();

            $db->write()->prepare(
                'INSERT INTO notification_preferences
                    (tenant_id, user_id, type, via_database, via_email, digest)
                 VALUES (1, :user_id, "attendance.absent", 0, 0, "off")'
            )->execute([':user_id' => $parentUserId]);

            $sent = (new NotificationDispatcher($db, $logger))->send(
                1, $parentUserId, 'attendance.absent', 'TEST silenced',
                'Should not appear', null, [], 'parent1@demoschool.test'
            );

            $t->assertFalse($sent['database'], 'An in-app row was written despite digest=off');
            $t->assertFalse($sent['email'], 'An email was queued despite digest=off');

            $t->assertSame(0, (int) $pdo->query(
                "SELECT COUNT(*) FROM notifications WHERE title = 'TEST silenced'"
            )->fetchColumn(), 'The silenced notification still reached the database');

            $clean();
        });

    $t->test('digest=off silences a type even when both channels are ON',
        function (TestRunner $t) use ($db, $pdo, $logger, $parentUserId, $clean): void {
            // THE TEST THE PREVIOUS ONE COULD NOT BE.
            //
            // The "silenced preference" test set via_database=0, via_email=0
            // AND digest='off' together — so removing the digest check entirely
            // changed nothing and the mutation survived. Here both channels are
            // explicitly ON and only the digest is off, which isolates the
            // kill-switch.
            //
            // This matters because digest='off' is the control a parent reaches
            // for when a system is noisy, and a silently ignored opt-out is the
            // kind of bug that ends up in a complaint rather than a bug report.
            $clean();

            $db->write()->prepare(
                'INSERT INTO notification_preferences
                    (tenant_id, user_id, type, via_database, via_email, digest)
                 VALUES (1, :user_id, "attendance.absent", 1, 1, "off")'
            )->execute([':user_id' => $parentUserId]);

            $sent = (new NotificationDispatcher($db, $logger))->send(
                1, $parentUserId, 'attendance.absent', 'TEST digest off',
                'Should be silenced', null, [], 'parent1@demoschool.test'
            );

            $t->assertFalse($sent['database'],
                'digest=off was ignored — an in-app row was written with both channels on');
            $t->assertFalse($sent['email'],
                'digest=off was ignored — an email was queued with both channels on');

            $t->assertSame(0, (int) $pdo->query(
                "SELECT COUNT(*) FROM notifications WHERE title = 'TEST digest off'"
            )->fetchColumn(), 'The silenced notification reached the database anyway');

            $clean();
        });

    $t->test('email-off still keeps the in-app record',
        function (TestRunner $t) use ($db, $pdo, $logger, $parentUserId, $clean): void {
            // Silencing email must not destroy the record of what happened —
            // the dashboard is also the parent's evidence that they were told.
            $clean();

            $db->write()->prepare(
                'INSERT INTO notification_preferences
                    (tenant_id, user_id, type, via_database, via_email, digest)
                 VALUES (1, :user_id, "attendance.absent", 1, 0, "instant")'
            )->execute([':user_id' => $parentUserId]);

            $sent = (new NotificationDispatcher($db, $logger))->send(
                1, $parentUserId, 'attendance.absent', 'TEST email off',
                'In app only', null, [], 'parent1@demoschool.test'
            );

            $t->assertTrue($sent['database'], 'The in-app record was suppressed too');
            $t->assertFalse($sent['email'], 'An email was queued despite via_email = 0');

            $clean();
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Tap 1: marking an absence alerts the guardian');

    $t->test('marking a child absent notifies their guardian, and only theirs',
        function (TestRunner $t) use ($call, $facultyToken, $pdo, $db, $child, $clean, $parentUserId): void {
            $clean();

            $date = (new DateTimeImmutable('-80 days'))->format('Y-m-d');
            while ((int) (new DateTimeImmutable($date))->format('N') >= 6) {
                $date = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
            }

            $db->write()->exec(
                "DELETE FROM attendance_sessions WHERE tenant_id = 1 AND attendance_date = '{$date}'"
            );

            $students = $pdo->query(
                "SELECT uid, id FROM students WHERE tenant_id = 1
                  AND section_id = {$child['section_id']} AND status = 'active'"
            )->fetchAll();

            $entries = array_map(
                static fn(array $s): array => [
                    'student_uid' => $s['uid'],
                    // Only the parent's own child is absent.
                    'status'      => (int) $s['id'] === (int) $child['id'] ? 'absent' : 'present',
                ],
                $students
            );

            $response = $call('POST', '/api/v1/attendance/mark', $facultyToken, [
                'class_uid'   => $child['class_uid'],
                'section_uid' => $child['section_uid'],
                'date'        => $date,
                'entries'     => $entries,
            ]);

            $t->assertSame(201, $response->status(), substr($response->body(), 0, 220));

            $mine = (int) $pdo->query(
                "SELECT COUNT(*) FROM notifications
                  WHERE user_id = {$parentUserId} AND type = 'attendance.absent'"
            )->fetchColumn();

            $t->assertSame(1, $mine, "Expected exactly 1 absence alert, got {$mine}");

            // No other guardian in the school may have been told about it.
            $others = (int) $pdo->query(
                "SELECT COUNT(*) FROM notifications
                  WHERE type = 'attendance.absent' AND user_id <> {$parentUserId}"
            )->fetchColumn();

            $t->assertSame(0, $others,
                "LEAK: {$others} other guardians were notified about a child that is not theirs");

            // Present students generate nothing — a system that emails on every
            // status is a system parents mute.
            $body = (string) $pdo->query(
                "SELECT body FROM notifications WHERE user_id = {$parentUserId}
                    AND type = 'attendance.absent' LIMIT 1"
            )->fetchColumn();

            $t->assertTrue(str_contains($body, 'marked absent'),
                'The alert does not say what happened: ' . $body);

            $db->write()->exec(
                "DELETE FROM attendance_sessions WHERE tenant_id = 1 AND attendance_date = '{$date}'"
            );
            $clean();
        });

    $t->test('re-marking the SAME absence does not notify the parent twice',
        function (TestRunner $t) use ($call, $facultyToken, $pdo, $db, $child, $clean, $parentUserId): void {
            // A queue promises AT-LEAST-once delivery, and a register can
            // legitimately be voided and re-marked. One absence must produce one
            // alert however many times the code executes — two messages about
            // the same absence is what makes a parent mute the channel, and a
            // muted channel means the real alerts stop landing too.
            $clean();

            $date = (new DateTimeImmutable('-88 days'))->format('Y-m-d');
            while ((int) (new DateTimeImmutable($date))->format('N') >= 6) {
                $date = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
            }

            $students = $pdo->query(
                "SELECT uid, id FROM students WHERE tenant_id = 1
                  AND section_id = {$child['section_id']} AND status = 'active'"
            )->fetchAll();

            $entries = array_map(
                static fn(array $s): array => [
                    'student_uid' => $s['uid'],
                    'status'      => (int) $s['id'] === (int) $child['id'] ? 'absent' : 'present',
                ],
                $students
            );

            $mark = static function () use ($call, $facultyToken, $child, $date, $entries, $db): int {
                $db->write()->exec(
                    "DELETE FROM attendance_sessions WHERE tenant_id = 1 AND attendance_date = '{$date}'"
                );

                return $call('POST', '/api/v1/attendance/mark', $facultyToken, [
                    'class_uid'   => $child['class_uid'],
                    'section_uid' => $child['section_uid'],
                    'date'        => $date,
                    'entries'     => $entries,
                ])->status();
            };

            $t->assertSame(201, $mark(), 'First marking failed');

            $afterFirst = (int) $pdo->query(
                "SELECT COUNT(*) FROM notifications
                  WHERE user_id = {$parentUserId} AND type = 'attendance.absent'"
            )->fetchColumn();

            $t->assertSame(1, $afterFirst, 'The first absence did not produce exactly one alert');

            $t->assertSame(201, $mark(), 'Second marking failed');

            $afterSecond = (int) $pdo->query(
                "SELECT COUNT(*) FROM notifications
                  WHERE user_id = {$parentUserId} AND type = 'attendance.absent'"
            )->fetchColumn();

            $t->assertSame(1, $afterSecond,
                'The same absence produced a second alert — the parent is told twice');

            $emails = (int) $pdo->query(
                "SELECT COUNT(*) FROM email_queue
                  WHERE template_key = 'attendance.absent'
                    AND to_email = (SELECT email FROM users WHERE id = {$parentUserId})"
            )->fetchColumn();

            $t->assertSame(1, $emails,
                "A duplicate absence email was queued: {$emails} messages for one absence");

            $db->write()->exec(
                "DELETE FROM attendance_sessions WHERE tenant_id = 1 AND attendance_date = '{$date}'"
            );
            $clean();
        });

    $t->test('a rolled-back register leaves NO alert behind',
        function (TestRunner $t) use ($call, $facultyToken, $pdo, $child, $clean): void {
            // The notification is queued inside the same transaction as the
            // register. If the mark fails, a parent must not be holding an
            // alert for attendance that was never recorded.
            $clean();

            $date = (new DateTimeImmutable('-85 days'))->format('Y-m-d');
            while ((int) (new DateTimeImmutable($date))->format('N') >= 6) {
                $date = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
            }

            // A deliberately invalid submission: one student short.
            $students = $pdo->query(
                "SELECT uid FROM students WHERE tenant_id = 1
                  AND section_id = {$child['section_id']} AND status = 'active'"
            )->fetchAll();

            $entries = array_map(
                static fn(array $s): array => ['student_uid' => $s['uid'], 'status' => 'absent'],
                $students
            );
            array_pop($entries);

            $response = $call('POST', '/api/v1/attendance/mark', $facultyToken, [
                'class_uid'   => $child['class_uid'],
                'section_uid' => $child['section_uid'],
                'date'        => $date,
                'entries'     => $entries,
            ]);

            $t->assertSame(422, $response->status());

            $t->assertSame(0, (int) $pdo->query(
                "SELECT COUNT(*) FROM notifications WHERE type = 'attendance.absent'"
            )->fetchColumn(), 'An alert survived a rejected register');

            $clean();
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Tap 2: leave decisions reach the submitter');

    $t->test('approving leave notifies the parent who submitted it',
        function (TestRunner $t) use ($call, $adminToken, $parentToken, $pdo, $db,
                                      $child, $parentUserId, $clean): void {
            $clean();
            $db->write()->exec(
                "UPDATE attendance_records SET leave_request_id = NULL
                  WHERE leave_request_id IN (SELECT id FROM (
                        SELECT id FROM leave_requests WHERE reason LIKE 'TEST:%') x)"
            );
            $db->write()->exec("DELETE FROM leave_requests WHERE reason LIKE 'TEST:%'");

            $day = (new DateTimeImmutable('-30 days'))->format('Y-m-d');
            while ((int) (new DateTimeImmutable($day))->format('N') >= 6) {
                $day = (new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
            }

            $applied = $call('POST', '/api/v1/leave', $parentToken, [
                'from_date'   => $day,
                'to_date'     => $day,
                'reason'      => 'TEST: notification on approval',
                'student_uid' => $child['uid'],
            ]);

            $t->assertSame(201, $applied->status(), substr($applied->body(), 0, 200));

            $approved = $call('POST', '/api/v1/leave/' . $applied->decoded()['data']['uid'] . '/approve',
                $adminToken, ['note' => 'Approved for the test']);

            $t->assertSame(200, $approved->status(), substr($approved->body(), 0, 200));

            $notification = $pdo->query(
                "SELECT title, body FROM notifications
                  WHERE user_id = {$parentUserId} AND type = 'leave.approved' LIMIT 1"
            )->fetch();

            $t->assertTrue($notification !== false,
                'The parent who submitted the request was not told it was approved');

            $queued = (int) $pdo->query(
                "SELECT COUNT(*) FROM email_queue
                  WHERE to_email = 'parent1@demoschool.test' AND subject = 'Leave approved'"
            )->fetchColumn();

            $t->assertTrue($queued > 0, 'No approval email was queued');

            $db->write()->exec(
                "UPDATE attendance_records SET leave_request_id = NULL
                  WHERE leave_request_id IN (SELECT id FROM (
                        SELECT id FROM leave_requests WHERE reason LIKE 'TEST:%') x)"
            );
            $db->write()->exec("DELETE FROM leave_requests WHERE reason LIKE 'TEST:%'");
            $clean();
        });

    $t->test('rejecting leave tells the submitter why',
        function (TestRunner $t) use ($call, $adminToken, $parentToken, $pdo, $db,
                                      $child, $parentUserId, $clean): void {
            $clean();
            $db->write()->exec("DELETE FROM leave_requests WHERE reason LIKE 'TEST:%'");

            $day = (new DateTimeImmutable('-33 days'))->format('Y-m-d');
            while ((int) (new DateTimeImmutable($day))->format('N') >= 6) {
                $day = (new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
            }

            $applied = $call('POST', '/api/v1/leave', $parentToken, [
                'from_date'   => $day,
                'to_date'     => $day,
                'reason'      => 'TEST: notification on rejection',
                'student_uid' => $child['uid'],
            ]);

            $t->assertSame(201, $applied->status(), substr($applied->body(), 0, 200));

            $call('POST', '/api/v1/leave/' . $applied->decoded()['data']['uid'] . '/reject',
                $adminToken, ['note' => 'No medical certificate attached']);

            $body = (string) $pdo->query(
                "SELECT body FROM notifications
                  WHERE user_id = {$parentUserId} AND type = 'leave.rejected' LIMIT 1"
            )->fetchColumn();

            $t->assertTrue($body !== '', 'The submitter was not told the request was rejected');
            $t->assertTrue(str_contains($body, 'No medical certificate'),
                'The rejection reason was not passed on — a rejection without a reason is useless');

            $db->write()->exec("DELETE FROM leave_requests WHERE reason LIKE 'TEST:%'");
            $clean();
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Tap 3: the API\'s promise about reports is now true');

    $t->test('a completed report notifies the person who asked for it',
        function (TestRunner $t) use ($call, $adminToken, $pdo, $db, $clean): void {
            $clean();

            $target = $pdo->query(
                "SELECT sec.uid AS section_uid, YEAR(r.attendance_date) AS y,
                        MONTH(r.attendance_date) AS m
                   FROM attendance_records r
                   JOIN students s ON s.id = r.student_id AND s.tenant_id = r.tenant_id
                   JOIN sections sec ON sec.id = s.section_id AND sec.tenant_id = s.tenant_id
                  WHERE r.tenant_id = 1 AND r.subject_id IS NULL
               GROUP BY sec.id, y, m ORDER BY COUNT(*) DESC LIMIT 1"
            )->fetch();

            Env::set('REPORT_SYNC_ROW_LIMIT', '1');

            $queued = $call('GET', '/api/v1/reports/monthly-register', $adminToken, [], [
                'section_uid' => $target['section_uid'],
                'year'        => (string) $target['y'],
                'month'       => (string) $target['m'],
                'format'      => 'csv',
            ]);

            Env::set('REPORT_SYNC_ROW_LIMIT', '5000');

            $t->assertSame(202, $queued->status());
            $jobUid = $queued->decoded()['data']['job_uid'];

            shell_exec('php ' . escapeshellarg(SAMS_ROOT . '/app/Console/run.php')
                . ' queue:work --queue=reports --limit=5 2>&1');

            $adminId = (int) $pdo->query(
                "SELECT id FROM users WHERE email = 'admin@demoschool.test'"
            )->fetchColumn();

            $notification = $pdo->query(
                "SELECT action_url, body FROM notifications
                  WHERE user_id = {$adminId} AND type = 'report.ready' LIMIT 1"
            )->fetch();

            $t->assertTrue($notification !== false,
                'The API said "you will be notified" and nothing notified');
            $t->assertTrue(str_contains((string) $notification['action_url'], $jobUid),
                'The notification does not link to the report');

            // Tidy up: report_jobs before file_storage (composite FK).
            $job = $pdo->query("SELECT file_id FROM report_jobs WHERE uid = '{$jobUid}'")->fetch();

            if ($job !== false && $job['file_id'] !== null) {
                $path = (string) $pdo->query(
                    "SELECT storage_path FROM file_storage WHERE id = {$job['file_id']}"
                )->fetchColumn();

                $db->write()->exec("DELETE FROM report_jobs WHERE uid = '{$jobUid}'");
                $db->write()->exec("DELETE FROM file_storage WHERE id = {$job['file_id']}");
                @unlink(SAMS_ROOT . '/' . $path);
            } else {
                $db->write()->exec("DELETE FROM report_jobs WHERE uid = '{$jobUid}'");
            }

            $clean();
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('The notification API');

    $t->test('a user reads only their OWN notifications',
        function (TestRunner $t) use ($call, $adminToken, $parentToken, $db, $logger,
                                      $parentUserId, $pdo, $clean): void {
            $clean();

            $adminId = (int) $pdo->query(
                "SELECT id FROM users WHERE email = 'admin@demoschool.test'"
            )->fetchColumn();

            $dispatcher = new NotificationDispatcher($db, $logger);
            $dispatcher->send(1, $parentUserId, 'attendance.absent', 'TEST for parent', 'x');
            $dispatcher->send(1, $adminId, 'report.ready', 'TEST for admin', 'x');

            $parentView = $call('GET', '/api/v1/notifications', $parentToken)->decoded()['data'];
            $adminView  = $call('GET', '/api/v1/notifications', $adminToken)->decoded()['data'];

            $parentTitles = array_column($parentView, 'title');
            $adminTitles  = array_column($adminView, 'title');

            $t->assertTrue(in_array('TEST for parent', $parentTitles, true),
                'The parent cannot see their own notification');
            $t->assertFalse(in_array('TEST for admin', $parentTitles, true),
                'LEAK: the parent can read the administrator\'s notifications');
            $t->assertFalse(in_array('TEST for parent', $adminTitles, true),
                'LEAK: the administrator can read a parent\'s notifications');

            $clean();
        });

    $t->test('marking read updates the count, and another user\'s uid is a 404',
        function (TestRunner $t) use ($call, $adminToken, $parentToken, $db, $logger,
                                      $parentUserId, $pdo, $clean): void {
            $clean();

            (new NotificationDispatcher($db, $logger))
                ->send(1, $parentUserId, 'attendance.absent', 'TEST unread', 'x');

            $before = $call('GET', '/api/v1/notifications/unread-count', $parentToken)
                ->decoded()['data']['unread'];

            $t->assertTrue($before >= 1, 'The unread count did not include the new notification');

            $uid = (string) $pdo->query(
                "SELECT uid FROM notifications WHERE user_id = {$parentUserId} LIMIT 1"
            )->fetchColumn();

            // The administrator must not be able to mark a parent's notification read.
            $t->assertSame(404, $call('POST', "/api/v1/notifications/{$uid}/read", $adminToken)->status(),
                'LEAK: one user marked another user\'s notification as read');

            $t->assertSame(200, $call('POST', "/api/v1/notifications/{$uid}/read", $parentToken)->status());

            $after = $call('GET', '/api/v1/notifications/unread-count', $parentToken)
                ->decoded()['data']['unread'];

            $t->assertSame($before - 1, $after, 'The unread count did not decrease');

            $clean();
        });

    $t->test('a preference can be set through the API, and an unknown type is refused',
        function (TestRunner $t) use ($call, $parentToken, $pdo, $parentUserId, $clean): void {
            $clean();

            $ok = $call('PUT', '/api/v1/notifications/preferences', $parentToken, [
                'type'      => 'attendance.absent',
                'via_email' => false,
                'digest'    => 'daily',
            ]);

            $t->assertSame(200, $ok->status(), substr($ok->body(), 0, 200));

            $row = $pdo->query(
                "SELECT via_email, digest FROM notification_preferences
                  WHERE user_id = {$parentUserId} AND type = 'attendance.absent'"
            )->fetch();

            $t->assertSame(0, (int) $row['via_email'], 'The preference was not saved');
            $t->assertSame('daily', $row['digest']);

            $bad = $call('PUT', '/api/v1/notifications/preferences', $parentToken, [
                'type' => 'made.up.type',
            ]);

            $t->assertSame(404, $bad->status(),
                'A preference was accepted for a notification type that does not exist');

            $clean();
        });

    $clean();
};
