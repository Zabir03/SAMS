<?php

declare(strict_types=1);

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * ATTENDANCE CORRECTIONS AND THE LEAVE → ATTENDANCE LINK.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Two things are proved here that were previously only claimed:
 *
 *   1. The correction audit trail. It was written in Phase 4 and shipped
 *      untested — an untested audit trail is a claim, not a control.
 *
 *   2. Approving leave rewrites attendance already recorded. A child marked
 *      absent on Tuesday whose leave is approved on Thursday must not still
 *      read "absent", or the percentage contradicts the approval and the school
 *      gets a phone call it cannot answer.
 */

use App\Core\Application;
use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\Request;
use App\Core\Response;

return static function (TestRunner $t): void {

    Env::load(SAMS_ROOT . '/.env');
    Config::load(SAMS_ROOT . '/config');

    $db  = new Database(Config::get('database', []));
    $pdo = $db->read();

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
    $facultyToken = $login('faculty1@demoschool.test');
    $parentToken  = $login('parent1@demoschool.test');
    $studentToken = $login('student1@demoschool.test');

    if ($adminToken === null) {
        echo "\n  \033[33mSKIPPED: correction and leave tests need the demo data.\033[0m\n";

        return;
    }

    /** A recent attendance record for the parent's own child. */
    $childRecord = $pdo->query(
        "SELECT r.uid AS record_uid, r.status, r.student_id, s.uid AS student_uid,
                r.attendance_date
           FROM attendance_records r
           JOIN students s ON s.id = r.student_id AND s.tenant_id = r.tenant_id
           JOIN parent_students ps ON ps.student_id = s.id
           JOIN guardians g ON g.id = ps.guardian_id
           JOIN users u ON u.id = g.user_id
          WHERE u.email = 'parent1@demoschool.test'
       ORDER BY r.attendance_date DESC
          LIMIT 1"
    )->fetch();

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Attendance corrections');

    $t->test('a teacher CANNOT correct by default — it is not in the faculty role',
        function (TestRunner $t) use ($call, $facultyToken, $childRecord): void {
            // Correcting a finalised record is the action most open to abuse,
            // so a school must grant it deliberately rather than receiving it
            // with the faculty role.
            $response = $call('PATCH', '/api/v1/attendance/records/' . $childRecord['record_uid'],
                $facultyToken, ['status' => 'present', 'reason' => 'Marked in error']);

            $t->assertSame(403, $response->status(),
                'A teacher corrected attendance without the permission being granted');
        });

    $t->test('a correction without a reason is refused',
        function (TestRunner $t) use ($call, $adminToken, $childRecord): void {
            $response = $call('PATCH', '/api/v1/attendance/records/' . $childRecord['record_uid'],
                $adminToken, ['status' => 'present', 'reason' => 'x']);

            $t->assertSame(422, $response->status(),
                'A correction was accepted without an explanation');
        });

    $t->test('an admin can correct, and the OLD VALUE SURVIVES',
        function (TestRunner $t) use ($call, $adminToken, $childRecord, $pdo, $db): void {
            $original = (string) $childRecord['status'];
            $target   = $original === 'present' ? 'absent' : 'present';

            $response = $call('PATCH', '/api/v1/attendance/records/' . $childRecord['record_uid'],
                $adminToken, ['status' => $target, 'reason' => 'Register was marked in error']);

            $t->assertSame(200, $response->status(), substr($response->body(), 0, 220));

            $data = $response->decoded()['data'];
            $t->assertSame($original, $data['old_status']);
            $t->assertSame($target, $data['new_status']);

            // The record changed...
            $stmt = $pdo->prepare('SELECT status, is_corrected, weight FROM attendance_records WHERE uid = :uid');
            $stmt->execute([':uid' => $childRecord['record_uid']]);
            $row = $stmt->fetch();

            $t->assertSame($target, $row['status']);
            $t->assertSame(1, (int) $row['is_corrected'], 'The record was not flagged as corrected');

            // ...and the original is preserved in the append-only trail.
            $stmt = $pdo->prepare(
                'SELECT old_status, new_status, reason, days_after_event
                   FROM attendance_corrections c
                   JOIN attendance_records r ON r.id = c.record_id
                  WHERE r.uid = :uid ORDER BY c.id DESC LIMIT 1'
            );
            $stmt->execute([':uid' => $childRecord['record_uid']]);
            $trail = $stmt->fetch();

            $t->assertNotNull($trail, 'No correction row was written — the audit trail is missing');
            $t->assertSame($original, $trail['old_status'],
                'The trail does not preserve the original value');
            $t->assertSame('Register was marked in error', $trail['reason']);

            // Put it back, through the same audited path.
            $call('PATCH', '/api/v1/attendance/records/' . $childRecord['record_uid'],
                $adminToken, ['status' => $original, 'reason' => 'Reverting test correction']);
        });

    $t->test('the correction history endpoint returns the trail',
        function (TestRunner $t) use ($call, $adminToken, $childRecord): void {
            $response = $call('GET',
                '/api/v1/attendance/records/' . $childRecord['record_uid'] . '/history', $adminToken);

            $t->assertSame(200, $response->status());

            $history = $response->decoded()['data'];
            $t->assertTrue(count($history) >= 2,
                'The history should contain both the correction and its reversal');
            $t->assertTrue(isset($history[0]['corrected_by']), 'The trail does not record who made the change');
            $t->assertTrue(isset($history[0]['reason']), 'The trail does not record why');
        });

    $t->test('the session counts are rebuilt after a correction',
        function (TestRunner $t) use ($pdo, $childRecord): void {
            $stmt = $pdo->prepare(
                "SELECT s.present_count, s.absent_count,
                        (SELECT COUNT(*) FROM attendance_records r2
                          WHERE r2.session_id = s.id AND r2.status = 'present') AS actual_present,
                        (SELECT COUNT(*) FROM attendance_records r2
                          WHERE r2.session_id = s.id AND r2.status = 'absent') AS actual_absent
                   FROM attendance_sessions s
                   JOIN attendance_records r ON r.session_id = s.id
                  WHERE r.uid = :uid LIMIT 1"
            );
            $stmt->execute([':uid' => $childRecord['record_uid']]);
            $row = $stmt->fetch();

            $t->assertSame((int) $row['actual_present'], (int) $row['present_count'],
                'The cached present_count drifted from the records after a correction');
            $t->assertSame((int) $row['actual_absent'], (int) $row['absent_count'],
                'The cached absent_count drifted from the records after a correction');
        });

    $t->test('a correction on ANOTHER SCHOOL\'s record is a 404',
        function (TestRunner $t) use ($call, $adminToken, $pdo): void {
            $foreign = $pdo->query(
                'SELECT uid FROM attendance_records WHERE tenant_id = 2 LIMIT 1'
            )->fetchColumn();

            if ($foreign === false) {
                $t->assertTrue(true);   // second school has no attendance seeded
                return;
            }

            $response = $call('PATCH', '/api/v1/attendance/records/' . $foreign, $adminToken,
                ['status' => 'present', 'reason' => 'Cross tenant attempt']);

            $t->assertSame(404, $response->status(),
                'CRITICAL: an admin corrected another school\'s attendance record');
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Leave requests');

    /**
     * Remove test leave requests.
     *
     * The unlink step is REQUIRED, and the first version of this helper did not
     * have it: attendance_records.leave_request_id is ON DELETE RESTRICT, so
     * MySQL refuses to delete a leave request that a register still points at.
     *
     * That refusal is the schema working exactly as intended — approved leave
     * is part of a student's academic history and must not vanish while records
     * reference it. The test harness was wrong, not the constraint.
     */
    $cleanupLeave = static function () use ($db): void {
        $db->write()->exec(
            "UPDATE attendance_records
                SET leave_request_id = NULL
              WHERE tenant_id = 1
                AND leave_request_id IN (
                    SELECT id FROM (
                        SELECT id FROM leave_requests
                         WHERE tenant_id = 1 AND reason LIKE 'TEST:%'
                    ) AS doomed)"
        );

        $db->write()->exec(
            "DELETE FROM leave_requests WHERE tenant_id = 1 AND reason LIKE 'TEST:%'"
        );

        // Correction rows this suite generated. Left behind, they accumulate
        // and can silently satisfy a later assertion.
        $db->write()->exec(
            "DELETE FROM attendance_corrections
              WHERE tenant_id = 1
                AND (reason LIKE 'Leave request%'
                  OR reason IN ('Register was marked in error', 'Reverting test correction'))"
        );
    };

    $cleanupLeave();

    // A weekday in the recent past. Hardcoding "-9 days" made the suite pass or
    // fail depending on which day of the week it was run — a flaky test is
    // worse than no test, because it trains you to ignore red.
    $workingDay = static function (int $daysAgo) use ($db): string {
        $context = new \App\Services\Tenant\TenantContext(
            tenantId: 1, userId: 1, userUid: '01TESTWORKINGDAYPICKER00',
            roleSlug: 'school_admin', roleLevel: 10, permissions: [], academicYearId: 1,
        );

        $service = new \App\Services\Attendance\WorkingDayService($db, $context);
        $cursor  = new DateTimeImmutable("-{$daysAgo} days");

        for ($i = 0; $i < 20; $i++) {
            $date = $cursor->modify("-{$i} days")->format('Y-m-d');

            if ($service->isWorkingDay($date)) {
                return $date;
            }
        }

        return $cursor->format('Y-m-d');
    };

    $t->test('a student can apply for their own leave',
        function (TestRunner $t) use ($call, $studentToken, $workingDay): void {
            $from = $workingDay(9);
            $to   = $from;

            $response = $call('POST', '/api/v1/leave', $studentToken, [
                'from_date'  => $from,
                'to_date'    => $to,
                'reason'     => 'TEST: fever, seen by the school doctor',
                'leave_type' => 'sick',
            ]);

            $t->assertSame(201, $response->status(), substr($response->body(), 0, 220));
            $t->assertSame('pending', $response->decoded()['data']['status']);
        });

    $t->test('total_days excludes weekends and holidays',
        function (TestRunner $t) use ($call, $studentToken, $cleanupLeave): void {
            $cleanupLeave();

            // Friday through Monday: four calendar days, two working days.
            $friday = new DateTimeImmutable('last friday');
            $monday = $friday->modify('+3 days');

            $response = $call('POST', '/api/v1/leave', $studentToken, [
                'from_date' => $friday->format('Y-m-d'),
                'to_date'   => $monday->format('Y-m-d'),
                'reason'    => 'TEST: family travel over the weekend',
            ]);

            $t->assertSame(201, $response->status(), substr($response->body(), 0, 220));
            $t->assertSame(2, $response->decoded()['data']['total_days'],
                'A Friday-to-Monday request should be 2 working days, not 4 calendar days');
        });

    $t->test('an overlapping request is refused',
        function (TestRunner $t) use ($call, $studentToken): void {
            $friday = (new DateTimeImmutable('last friday'))->format('Y-m-d');

            $response = $call('POST', '/api/v1/leave', $studentToken, [
                'from_date' => $friday,
                'to_date'   => $friday,
                'reason'    => 'TEST: duplicate request for the same day',
            ]);

            $t->assertSame(409, $response->status(),
                'Two overlapping requests were allowed — the leave balance would double-count');
        });

    $t->test('a parent can apply for their own child',
        function (TestRunner $t) use ($call, $parentToken, $childRecord, $cleanupLeave, $workingDay): void {
            // Uses the FK-aware helper, not a raw DELETE — attendance records
            // may still point at a test leave request.
            $cleanupLeave();

            $day = $workingDay(12);

            $response = $call('POST', '/api/v1/leave', $parentToken, [
                'from_date'   => $day,
                'to_date'     => $day,
                'reason'      => 'TEST: dental appointment',
                'student_uid' => $childRecord['student_uid'],
            ]);

            $t->assertSame(201, $response->status(), substr($response->body(), 0, 220));
        });

    $t->test('a parent CANNOT apply for another family\'s child',
        function (TestRunner $t) use ($call, $parentToken, $childRecord, $pdo, $workingDay): void {
            $stranger = $pdo->query(
                "SELECT uid FROM students WHERE tenant_id = 1
                  AND uid <> '{$childRecord['student_uid']}' LIMIT 1"
            )->fetchColumn();

            $response = $call('POST', '/api/v1/leave', $parentToken, [
                'from_date'   => $workingDay(15),
                'to_date'     => $workingDay(15),
                'reason'      => 'TEST: applying for a child that is not mine',
                'student_uid' => $stranger,
            ]);

            // 404, not 403 — a 403 would confirm the student exists here.
            $t->assertSame(404, $response->status(),
                'IDOR: a parent applied for leave for another family\'s child');
        });

    $t->test('a student cannot approve their own leave',
        function (TestRunner $t) use ($call, $studentToken, $cleanupLeave, $workingDay): void {
            // Creates its own request rather than reusing one an earlier test
            // happened to leave behind. The first version depended on that, and
            // when the preceding test failed there was no pending request — so
            // this one reported "a student passed the approval gate" when what
            // had actually happened was a 404 on an empty uid. A test that
            // depends on another test's leftovers reports the wrong failure.
            $cleanupLeave();

            $day = $workingDay(20);

            $applied = $call('POST', '/api/v1/leave', $studentToken, [
                'from_date' => $day,
                'to_date'   => $day,
                'reason'    => 'TEST: student attempting to self-approve',
            ]);

            $t->assertSame(201, $applied->status(), 'Setup failed: ' . substr($applied->body(), 0, 200));

            $uid      = $applied->decoded()['data']['uid'];
            $response = $call('POST', '/api/v1/leave/' . $uid . '/approve', $studentToken);

            $t->assertSame(403, $response->status(),
                'A student passed the leave approval gate (got ' . $response->status() . ')');
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('THE LINK: approving leave rewrites attendance');

    $t->test('approval changes absent records to leave, with an audit trail',
        function (TestRunner $t) use ($call, $adminToken, $parentToken, $childRecord, $pdo, $db, $cleanupLeave): void {
            $cleanupLeave();

            $date      = (string) $childRecord['attendance_date'];
            $studentId = (int) $childRecord['student_id'];

            // Force the day to 'absent' so there is something to reconcile.
            $db->write()->prepare(
                "UPDATE attendance_records SET status = 'absent', weight = 0.00
                  WHERE tenant_id = 1 AND student_id = :student_id AND attendance_date = :date"
            )->execute([':student_id' => $studentId, ':date' => $date]);

            $before = (int) $pdo->query(
                "SELECT COUNT(*) FROM attendance_records
                  WHERE tenant_id = 1 AND student_id = {$studentId}
                    AND attendance_date = '{$date}' AND status = 'absent'"
            )->fetchColumn();

            $t->assertTrue($before > 0, 'Test setup failed — no absent record to reconcile');

            $applied = $call('POST', '/api/v1/leave', $parentToken, [
                'from_date'   => $date,
                'to_date'     => $date,
                'reason'      => 'TEST: approved leave should rewrite the register',
                'student_uid' => $childRecord['student_uid'],
            ]);

            $t->assertSame(201, $applied->status(), substr($applied->body(), 0, 220));
            $leaveUid = $applied->decoded()['data']['uid'];

            $approved = $call('POST', '/api/v1/leave/' . $leaveUid . '/approve', $adminToken,
                ['note' => 'Medical note received']);

            $t->assertSame(200, $approved->status(), substr($approved->body(), 0, 220));
            $t->assertTrue($approved->decoded()['data']['attendance_updated'] > 0,
                'Approval reported no attendance updates');

            // The register now reads 'leave'.
            $after = (int) $pdo->query(
                "SELECT COUNT(*) FROM attendance_records
                  WHERE tenant_id = 1 AND student_id = {$studentId}
                    AND attendance_date = '{$date}' AND status = 'leave'"
            )->fetchColumn();

            $t->assertSame($before, $after,
                'Approving leave did not rewrite the attendance records for those dates');

            // And the rewrite is audited exactly like a manual correction.
            //
            // SCOPED TO THIS LEAVE UID, deliberately. The first version counted
            // any row with reason LIKE 'Leave request%', which meant twelve
            // rows left behind by earlier runs satisfied it — so a mutation
            // that disabled the audit trail entirely still passed. An assertion
            // that can be satisfied by yesterday's data is not an assertion.
            $trail = (int) $pdo->query(
                "SELECT COUNT(*) FROM attendance_corrections
                  WHERE tenant_id = 1 AND student_id = {$studentId}
                    AND new_status = 'leave'
                    AND reason = 'Leave request {$leaveUid} approved'"
            )->fetchColumn();

            $t->assertSame($before, $trail,
                'The leave rewrite left no audit trail for THIS request — a silent change '
                . 'to a finalised record');

            // The link back to the request is recorded on the record itself.
            $linked = (int) $pdo->query(
                "SELECT COUNT(*) FROM attendance_records r
                   JOIN leave_requests lr ON lr.id = r.leave_request_id
                  WHERE r.tenant_id = 1 AND lr.uid = '{$leaveUid}'"
            )->fetchColumn();

            $t->assertTrue($linked > 0, 'Records were not linked back to the leave request');
        });

    $t->test('approving twice is refused', function (TestRunner $t) use ($call, $adminToken, $pdo): void {
        $uid = $pdo->query(
            "SELECT uid FROM leave_requests WHERE tenant_id = 1 AND status = 'approved'
              AND reason LIKE 'TEST:%' LIMIT 1"
        )->fetchColumn();

        $response = $call('POST', '/api/v1/leave/' . $uid . '/approve', $adminToken);

        $t->assertSame(409, $response->status(),
            'A request was approved twice — attendance would be rewritten again');
    });

    $t->test('rejection does NOT touch attendance',
        function (TestRunner $t) use ($call, $adminToken, $parentToken, $childRecord, $pdo, $cleanupLeave): void {
            $cleanupLeave();

            $date = (new DateTimeImmutable((string) $childRecord['attendance_date']))
                ->modify('-1 day')->format('Y-m-d');

            $studentId = (int) $childRecord['student_id'];

            $statusBefore = $pdo->query(
                "SELECT status FROM attendance_records
                  WHERE tenant_id = 1 AND student_id = {$studentId}
                    AND attendance_date = '{$date}' LIMIT 1"
            )->fetchColumn();

            $applied = $call('POST', '/api/v1/leave', $parentToken, [
                'from_date'   => $date,
                'to_date'     => $date,
                'reason'      => 'TEST: this request will be rejected',
                'student_uid' => $childRecord['student_uid'],
            ]);

            if ($applied->status() !== 201) {
                $t->assertTrue(true);   // no working day / overlap — nothing to assert
                return;
            }

            $call('POST', '/api/v1/leave/' . $applied->decoded()['data']['uid'] . '/reject',
                $adminToken, ['note' => 'No supporting document supplied']);

            $statusAfter = $pdo->query(
                "SELECT status FROM attendance_records
                  WHERE tenant_id = 1 AND student_id = {$studentId}
                    AND attendance_date = '{$date}' LIMIT 1"
            )->fetchColumn();

            $t->assertSame($statusBefore, $statusAfter,
                'A REJECTED leave request altered the attendance register');
        });

    $t->test('the leave list is scoped — a parent sees only their own submissions',
        function (TestRunner $t) use ($call, $parentToken, $adminToken): void {
            $parentView = $call('GET', '/api/v1/leave', $parentToken);
            $adminView  = $call('GET', '/api/v1/leave', $adminToken);

            $t->assertSame(200, $parentView->status());
            $t->assertSame(200, $adminView->status());

            $parentCount = count($parentView->decoded()['data']);
            $adminCount  = count($adminView->decoded()['data']);

            $t->assertTrue($adminCount >= $parentCount,
                'A parent sees more leave requests than the approver — the scope is inverted');
        });

    $cleanupLeave();
};
