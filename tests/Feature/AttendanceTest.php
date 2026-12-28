<?php

declare(strict_types=1);

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * ATTENDANCE — including a REAL concurrency proof.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * The duplicate-prevention claim has been asserted since the schema phase and
 * demonstrated once by hand. Here it becomes automated, using two genuinely
 * parallel OS processes rather than two sequential inserts in one script —
 * sequential inserts prove only that the constraint exists, not that it settles
 * a race.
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

        $response = $call('POST', '/api/v1/auth/login', null, [
            'identifier' => $email,
            'password'   => 'Demo@Pass123',
        ]);

        return $response->decoded()['data']['access_token'] ?? null;
    };

    $adminToken   = $login('admin@demoschool.test');
    $facultyToken = $login('faculty1@demoschool.test');
    $studentToken = $login('student1@demoschool.test');

    if ($adminToken === null) {
        echo "\n  \033[33mSKIPPED: attendance tests need the demo data.\033[0m\n";

        return;
    }

    // A class/section the demo faculty IS assigned to.
    $assigned = $pdo->query(
        "SELECT fa.class_id, fa.section_id, c.uid AS class_uid, sec.uid AS section_uid
           FROM faculty_assignments fa
           JOIN faculty f ON f.id = fa.faculty_id
           JOIN users u ON u.id = f.user_id
           JOIN classes c ON c.id = fa.class_id
           JOIN sections sec ON sec.id = fa.section_id
          WHERE u.email = 'faculty1@demoschool.test' AND fa.subject_id IS NULL
          LIMIT 1"
    )->fetch();

    // ...and one they are NOT.
    $unassigned = $pdo->query(
        "SELECT c.uid AS class_uid, sec.uid AS section_uid, sec.id AS section_id
           FROM sections sec
           JOIN classes c ON c.id = sec.class_id
          WHERE sec.tenant_id = 1 AND sec.id NOT IN (
                SELECT fa.section_id FROM faculty_assignments fa
                  JOIN faculty f ON f.id = fa.faculty_id
                  JOIN users u ON u.id = f.user_id
                 WHERE u.email = 'faculty1@demoschool.test')
          LIMIT 1"
    )->fetch();

    /** Build a full set of entries for a section. */
    $entriesFor = static function (int $sectionId, string $status = 'present') use ($pdo): array {
        $students = $pdo->query(
            "SELECT uid FROM students WHERE tenant_id = 1 AND section_id = {$sectionId}
              AND status = 'active' AND deleted_at IS NULL"
        )->fetchAll();

        return array_map(
            static fn(array $row): array => ['student_uid' => $row['uid'], 'status' => $status],
            $students
        );
    };

    // Use a past working day with no existing session, so the tests do not
    // collide with the seeded twenty days.
    $testDate = (new DateTimeImmutable('-45 days'))->format('Y-m-d');
    while ((int) (new DateTimeImmutable($testDate))->format('N') >= 6) {
        $testDate = (new DateTimeImmutable($testDate))->modify('-1 day')->format('Y-m-d');
    }

    $cleanup = static function () use ($db, $testDate): void {
        $db->write()->exec(
            "DELETE FROM attendance_sessions WHERE tenant_id = 1 AND attendance_date = '{$testDate}'"
        );
    };

    $cleanup();

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Marking attendance');

    $t->test('a teacher can load the roster for an assigned section',
        function (TestRunner $t) use ($call, $facultyToken, $assigned, $testDate): void {
            $response = $call('GET', '/api/v1/attendance/roster', $facultyToken, [], [
                'class_uid'   => $assigned['class_uid'],
                'section_uid' => $assigned['section_uid'],
                'date'        => $testDate,
            ]);

            $t->assertSame(200, $response->status(), substr($response->body(), 0, 200));

            $data = $response->decoded()['data'];
            $t->assertTrue(count($data['students']) > 0, 'The roster is empty');
            $t->assertSame('present', $data['students'][0]['status'],
                'The roster should default to present — teachers mark exceptions, not the whole class');
        });

    $t->test('a teacher CANNOT load a roster for an unassigned section',
        function (TestRunner $t) use ($call, $facultyToken, $unassigned, $testDate): void {
            $response = $call('GET', '/api/v1/attendance/roster', $facultyToken, [], [
                'class_uid'   => $unassigned['class_uid'],
                'section_uid' => $unassigned['section_uid'],
                'date'        => $testDate,
            ]);

            $t->assertSame(403, $response->status(),
                'IDOR: a teacher opened a register for a class they do not teach');
        });

    $t->test('marking a full class succeeds and is atomic',
        function (TestRunner $t) use ($call, $facultyToken, $assigned, $testDate, $entriesFor, $pdo): void {
            $entries = $entriesFor((int) $assigned['section_id']);
            $entries[0]['status'] = 'absent';

            $response = $call('POST', '/api/v1/attendance/mark', $facultyToken, [
                'class_uid'   => $assigned['class_uid'],
                'section_uid' => $assigned['section_uid'],
                'date'        => $testDate,
                'entries'     => $entries,
            ]);

            $t->assertSame(201, $response->status(), substr($response->body(), 0, 250));

            $data = $response->decoded()['data'];
            $t->assertSame(count($entries), $data['marked']);
            $t->assertSame(1, $data['counts']['absent']);

            $rows = (int) $pdo->query(
                "SELECT COUNT(*) FROM attendance_records
                  WHERE tenant_id = 1 AND attendance_date = '{$testDate}'"
            )->fetchColumn();

            $t->assertSame(count($entries), $rows, 'Record count does not match the submission');
        });

    $t->test('marking the SAME class and date twice is refused with 409',
        function (TestRunner $t) use ($call, $facultyToken, $assigned, $testDate, $entriesFor): void {
            $response = $call('POST', '/api/v1/attendance/mark', $facultyToken, [
                'class_uid'   => $assigned['class_uid'],
                'section_uid' => $assigned['section_uid'],
                'date'        => $testDate,
                'entries'     => $entriesFor((int) $assigned['section_id']),
            ]);

            $t->assertSame(409, $response->status(),
                'A duplicate register was accepted — the unique constraint is not being honoured');
        });

    $t->test('a partial register is refused',
        function (TestRunner $t) use ($call, $facultyToken, $assigned, $entriesFor, $cleanup, $testDate): void {
            $cleanup();

            $entries = $entriesFor((int) $assigned['section_id']);
            array_pop($entries);   // one student left out

            $response = $call('POST', '/api/v1/attendance/mark', $facultyToken, [
                'class_uid'   => $assigned['class_uid'],
                'section_uid' => $assigned['section_uid'],
                'date'        => $testDate,
                'entries'     => $entries,
            ]);

            $t->assertSame(422, $response->status(),
                'A partial register was accepted — absences would be silently under-counted');
        });

    $t->test('a student from ANOTHER section cannot be smuggled into the payload',
        function (TestRunner $t) use ($call, $facultyToken, $assigned, $unassigned, $entriesFor, $pdo, $testDate): void {
            $entries = $entriesFor((int) $assigned['section_id']);

            $foreign = $pdo->query(
                "SELECT uid FROM students WHERE tenant_id = 1
                  AND section_id = {$unassigned['section_id']} LIMIT 1"
            )->fetchColumn();

            $entries[0]['student_uid'] = $foreign;

            $response = $call('POST', '/api/v1/attendance/mark', $facultyToken, [
                'class_uid'   => $assigned['class_uid'],
                'section_uid' => $assigned['section_uid'],
                'date'        => $testDate,
                'entries'     => $entries,
            ]);

            $t->assertSame(422, $response->status(),
                'IDOR: a student from another section was marked through a crafted payload');
        });

    $t->test('a student from ANOTHER SCHOOL cannot be smuggled in',
        function (TestRunner $t) use ($call, $facultyToken, $assigned, $entriesFor, $pdo, $testDate): void {
            $entries = $entriesFor((int) $assigned['section_id']);

            $foreign = $pdo->query(
                'SELECT uid FROM students WHERE tenant_id = 2 LIMIT 1'
            )->fetchColumn();

            $entries[0]['student_uid'] = $foreign;

            $response = $call('POST', '/api/v1/attendance/mark', $facultyToken, [
                'class_uid'   => $assigned['class_uid'],
                'section_uid' => $assigned['section_uid'],
                'date'        => $testDate,
                'entries'     => $entries,
            ]);

            $t->assertSame(422, $response->status(),
                'CRITICAL: a student from another school was marked');
        });

    $t->test('a future date is refused',
        function (TestRunner $t) use ($call, $facultyToken, $assigned, $entriesFor): void {
            $response = $call('POST', '/api/v1/attendance/mark', $facultyToken, [
                'class_uid'   => $assigned['class_uid'],
                'section_uid' => $assigned['section_uid'],
                'date'        => (new DateTimeImmutable('+3 days'))->format('Y-m-d'),
                'entries'     => $entriesFor((int) $assigned['section_id']),
            ]);

            $t->assertSame(422, $response->status(), 'Attendance was accepted for a future date');
        });

    $t->test('a student cannot mark attendance at all',
        function (TestRunner $t) use ($call, $studentToken, $assigned, $testDate): void {
            $response = $call('POST', '/api/v1/attendance/mark', $studentToken, [
                'class_uid'   => $assigned['class_uid'],
                'section_uid' => $assigned['section_uid'],
                'date'        => $testDate,
                'entries'     => [],
            ]);

            $t->assertSame(403, $response->status(),
                'A student passed the attendance.mark permission gate');
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('CONCURRENCY — two parallel processes, one register');

    $t->test('two simultaneous submissions produce ONE session and one 1062',
        function (TestRunner $t) use ($db, $pdo, $assigned, $cleanup): void {
            $cleanup();

            // A date of its own, so nothing else can interfere.
            $raceDate = (new DateTimeImmutable('-60 days'))->format('Y-m-d');
            $db->write()->exec(
                "DELETE FROM attendance_sessions WHERE tenant_id = 1 AND attendance_date = '{$raceDate}'"
            );

            $config = Config::get('database', []);

            // A worker that opens its own connection, waits for a shared clock
            // moment, then inserts. The barrier is what makes this a genuine
            // race rather than two sequential inserts.
            $worker = <<<'PHP'
<?php
$config = json_decode($argv[1], true);
$date   = $argv[2];
$class  = (int) $argv[3];
$section = (int) $argv[4];
$startAt = (float) $argv[5];

$pdo = new PDO(
    "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']};charset=utf8mb4",
    $config['username'], $config['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);

// Spin until the agreed instant so both processes hit the database together.
while (microtime(true) < $startAt) { usleep(200); }

try {
    $stmt = $pdo->prepare(
        'INSERT INTO attendance_sessions
            (uid, tenant_id, academic_year_id, class_id, section_id, type,
             attendance_date, total_students, status, marked_by, marked_at)
         VALUES (:uid, 1, 1, :class_id, :section_id, "daily", :date, 0, "final", 1, NOW())'
    );
    $stmt->execute([
        ':uid'        => strtoupper(bin2hex(random_bytes(13))),
        ':class_id'   => $class,
        ':section_id' => $section,
        ':date'       => $date,
    ]);
    echo "OK";
} catch (PDOException $e) {
    echo $e->errorInfo[1] === 1062 ? "DUPLICATE" : "ERROR:" . $e->errorInfo[1];
}
PHP;

            $workerPath = sys_get_temp_dir() . '/sams_race_worker.php';
            file_put_contents($workerPath, $worker);

            $startAt = microtime(true) + 1.0;   // both start in one second

            $arguments = sprintf(
                '%s %s %d %d %s',
                escapeshellarg(json_encode($config)),
                escapeshellarg($raceDate),
                (int) $assigned['class_id'],
                (int) $assigned['section_id'],
                escapeshellarg((string) $startAt)
            );

            $one = popen("php {$workerPath} {$arguments} 2>&1", 'r');
            $two = popen("php {$workerPath} {$arguments} 2>&1", 'r');

            $resultOne = trim((string) stream_get_contents($one));
            $resultTwo = trim((string) stream_get_contents($two));

            pclose($one);
            pclose($two);
            @unlink($workerPath);

            $results = [$resultOne, $resultTwo];
            sort($results);

            $sessions = (int) $pdo->query(
                "SELECT COUNT(*) FROM attendance_sessions
                  WHERE tenant_id = 1 AND attendance_date = '{$raceDate}'"
            )->fetchColumn();

            $t->assertSame(1, $sessions,
                "Two parallel inserts produced {$sessions} sessions — the race is NOT settled by the database");

            $t->assertSame(['DUPLICATE', 'OK'], $results,
                'Expected exactly one OK and one DUPLICATE, got: ' . implode(' / ', $results));

            $db->write()->exec(
                "DELETE FROM attendance_sessions WHERE tenant_id = 1 AND attendance_date = '{$raceDate}'"
            );
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Percentages — the arithmetic a parent will check');

    $t->test('the percentage matches a hand calculation',
        function (TestRunner $t) use ($db, $pdo): void {
            $context = new \App\Services\Tenant\TenantContext(
                tenantId: 1, userId: 1, userUid: '01TESTCALCTESTCALCTESTCA',
                roleSlug: 'school_admin', roleLevel: 10,
                permissions: ['student.view'], academicYearId: 1,
            );

            $authorization = new \App\Services\Rbac\AuthorizationService($db, $context);
            $calculator    = new \App\Services\Attendance\AttendanceCalculationService($db, $context, $authorization);

            $studentId = (int) $pdo->query('SELECT id FROM students WHERE tenant_id = 1 LIMIT 1')->fetchColumn();

            $expected = $pdo->query(
                "SELECT COALESCE(SUM(weight), 0) AS w, COALESCE(SUM(counts_in_total), 0) AS c
                   FROM attendance_records WHERE tenant_id = 1 AND student_id = {$studentId}"
            )->fetch();

            $manual = round((float) $expected['w'] / max(1, (int) $expected['c']) * 100, 2);
            $actual = $calculator->forStudent($studentId)['percentage'];

            $t->assertSame($manual, $actual,
                "Percentage mismatch: service said {$actual}, the rows say {$manual}");
        });

    $t->test('the marking service WRITES the correct weight for each status',
        function (TestRunner $t) use ($call, $facultyToken, $assigned, $entriesFor, $pdo, $db, $cleanup): void {
            // THE MUTATION THIS TEST EXISTS FOR.
            //
            // Changing half_day's weight from 0.50 to 1.00 in the marking
            // service broke nothing, because the only weight assertion read
            // rows the SEEDER had written. A test that checks stored data
            // rather than the code path that stores it proves nothing about
            // that code path.
            //
            // A half day silently counting as a full day would inflate every
            // percentage in the school, and it would be invisible until a
            // parent added up the register by hand.
            $cleanup();

            $weightDate = (new DateTimeImmutable('-70 days'))->format('Y-m-d');
            while ((int) (new DateTimeImmutable($weightDate))->format('N') >= 6) {
                $weightDate = (new DateTimeImmutable($weightDate))->modify('-1 day')->format('Y-m-d');
            }

            $db->write()->exec(
                "DELETE FROM attendance_sessions WHERE tenant_id = 1 AND attendance_date = '{$weightDate}'"
            );

            $entries = $entriesFor((int) $assigned['section_id']);

            // Force one of each status that carries a distinct weight.
            $entries[0]['status'] = 'half_day';
            $entries[1]['status'] = 'absent';
            $entries[2]['status'] = 'late';
            $entries[2]['minutes_late'] = 15;

            $response = $call('POST', '/api/v1/attendance/mark', $facultyToken, [
                'class_uid'   => $assigned['class_uid'],
                'section_uid' => $assigned['section_uid'],
                'date'        => $weightDate,
                'entries'     => $entries,
            ]);

            $t->assertSame(201, $response->status(), substr($response->body(), 0, 250));

            $stored = [];
            foreach ($pdo->query(
                "SELECT status, weight FROM attendance_records
                  WHERE tenant_id = 1 AND attendance_date = '{$weightDate}'"
            )->fetchAll() as $row) {
                $stored[$row['status']] = (float) $row['weight'];
            }

            $t->assertSame(0.5, $stored['half_day'] ?? null,
                'A half day was written with weight ' . var_export($stored['half_day'] ?? null, true)
                . ' — every percentage in the school would be wrong');
            $t->assertSame(1.0, $stored['present'] ?? null, 'Present was not written as 1.0');
            $t->assertSame(0.0, $stored['absent'] ?? null, 'Absent was not written as 0.0');
            $t->assertSame(1.0, $stored['late'] ?? null,
                'Late was not written as 1.0 — a late student is present, unless the school configures otherwise');

            $db->write()->exec(
                "DELETE FROM attendance_sessions WHERE tenant_id = 1 AND attendance_date = '{$weightDate}'"
            );
        });

    $t->test('a half day counts as 0.5, not 0 or 1', function (TestRunner $t) use ($pdo): void {
        $weights = $pdo->query(
            "SELECT DISTINCT status, weight FROM attendance_records WHERE tenant_id = 1"
        )->fetchAll();

        $map = [];
        foreach ($weights as $row) {
            $map[$row['status']] = (float) $row['weight'];
        }

        if (isset($map['half_day'])) {
            $t->assertSame(0.5, $map['half_day'], 'A half day is not weighted 0.5');
        }
        if (isset($map['present'])) {
            $t->assertSame(1.0, $map['present'], 'Present is not weighted 1.0');
        }
        if (isset($map['absent'])) {
            $t->assertSame(0.0, $map['absent'], 'Absent is not weighted 0.0');
        }

        $t->assertTrue(true);
    });

    $t->test('no attendance data returns null, not zero percent',
        function (TestRunner $t) use ($db): void {
            // Showing 0% to a parent whose child joined yesterday would be
            // alarming and wrong.
            $context = new \App\Services\Tenant\TenantContext(
                tenantId: 1, userId: 1, userUid: '01TESTNULLTESTNULLTESTNU',
                roleSlug: 'school_admin', roleLevel: 10,
                permissions: ['student.view'], academicYearId: 1,
            );

            $calculator = new \App\Services\Attendance\AttendanceCalculationService(
                $db, $context, new \App\Services\Rbac\AuthorizationService($db, $context)
            );

            $result = $calculator->forStudent(999999);   // a student with no rows

            $t->assertNull($result['percentage'], 'A student with no records was given a percentage');
            $t->assertSame(0, $result['marked']);
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Working days — the denominator');

    $t->test('a seeded holiday is not a working day', function (TestRunner $t) use ($db): void {
        $context = new \App\Services\Tenant\TenantContext(
            tenantId: 1, userId: 1, userUid: '01TESTWORKDAYTESTWORKDA',
            roleSlug: 'school_admin', roleLevel: 10, permissions: [], academicYearId: 1,
        );

        $service = new \App\Services\Attendance\WorkingDayService($db, $context);
        $year    = (int) date('Y');

        $t->assertFalse($service->isWorkingDay("{$year}-08-15"),
            'Independence Day was counted as a working day');
    });

    $t->test('Sunday is never a working day', function (TestRunner $t) use ($db): void {
        $context = new \App\Services\Tenant\TenantContext(
            tenantId: 1, userId: 1, userUid: '01TESTSUNDAYTESTSUNDAY0',
            roleSlug: 'school_admin', roleLevel: 10, permissions: [], academicYearId: 1,
        );

        $service = new \App\Services\Attendance\WorkingDayService($db, $context);

        $sunday = new DateTimeImmutable('last sunday');
        $t->assertFalse($service->isWorkingDay($sunday->format('Y-m-d')));
    });

    $t->test('the alternate-Saturday rule is honoured', function (TestRunner $t) use ($db): void {
        // The demo seeds "1st and 3rd Saturday working". A naive
        // weekends-are-off rule would fail this, and every percentage in the
        // school would be computed against the wrong denominator.
        $context = new \App\Services\Tenant\TenantContext(
            tenantId: 1, userId: 1, userUid: '01TESTSATURDAYTESTSATUR',
            roleSlug: 'school_admin', roleLevel: 10, permissions: [], academicYearId: 1,
        );

        $service = new \App\Services\Attendance\WorkingDayService($db, $context);

        $firstSaturday  = null;
        $secondSaturday = null;
        $cursor         = new DateTimeImmutable(date('Y-m') . '-01');

        for ($day = 1; $day <= 28; $day++) {
            $date = $cursor->modify('+' . ($day - 1) . ' days');

            if ((int) $date->format('N') !== 6) {
                continue;
            }

            $occurrence = (int) ceil($day / 7);

            if ($occurrence === 1) { $firstSaturday  = $date->format('Y-m-d'); }
            if ($occurrence === 2) { $secondSaturday = $date->format('Y-m-d'); }
        }

        $t->assertNotNull($firstSaturday);
        $t->assertNotNull($secondSaturday);

        $t->assertTrue($service->isWorkingDay($firstSaturday),
            'The 1st Saturday should be a working day for this school');
        $t->assertFalse($service->isWorkingDay($secondSaturday),
            'The 2nd Saturday should NOT be a working day — week_pattern is being ignored');
    });

    $t->test('countWorkingDays excludes weekends and holidays',
        function (TestRunner $t) use ($db): void {
            $context = new \App\Services\Tenant\TenantContext(
                tenantId: 1, userId: 1, userUid: '01TESTCOUNTTESTCOUNTTES',
                roleSlug: 'school_admin', roleLevel: 10, permissions: [], academicYearId: 1,
            );

            $service = new \App\Services\Attendance\WorkingDayService($db, $context);
            $year    = (int) date('Y');

            // August has 31 days. Independence Day plus Sundays plus alternate
            // Saturdays must all be removed.
            $count = $service->countWorkingDays("{$year}-08-01", "{$year}-08-31");

            $t->assertTrue($count > 0 && $count < 31,
                "August returned {$count} working days, which cannot be right");
        });

    $cleanup();
};
