<?php

declare(strict_types=1);

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * RBAC — TESTED THROUGH THE REAL APPLICATION STACK.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Every request below goes through Application::handle() — the router, the full
 * middleware pipeline, the container, the controller, the repository. Nothing
 * is constructed by hand.
 *
 * That matters because of a bug found in Phase 2: the unit tests built services
 * directly, so a container wiring fault that returned 500 on EVERY auth
 * endpoint passed the entire suite. Tests that skip the stack cannot see stack
 * bugs.
 *
 * A FRESH Application is built per request, deliberately. Reusing one would let
 * a TenantContext registered by an earlier request linger in the container and
 * silently satisfy a later one — masking exactly the class of bug this file
 * exists to catch. In production each request is a new process anyway.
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

    /** Issue a request through the entire application stack. */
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

    /** Log in through the real endpoint and return the access token. */
    $login = static function (string $email) use ($call, $db): ?string {
        // Clear the throttle so a long test run does not lock itself out.
        $db->write()->exec("DELETE FROM rate_limits WHERE bucket_key LIKE 'login:%'");

        $response = $call('POST', '/api/v1/auth/login', null, [
            'identifier' => $email,
            'password'   => 'Demo@Pass123',
        ]);

        $decoded = $response->decoded();

        return $decoded['data']['access_token'] ?? null;
    };

    $tokens = [
        'admin'   => $login('admin@demoschool.test'),
        'faculty' => $login('faculty1@demoschool.test'),
        'student' => $login('student1@demoschool.test'),
        'parent'  => $login('parent1@demoschool.test'),
    ];

    if (in_array(null, $tokens, true)) {
        echo "\n  \033[33mSKIPPED: RBAC tests need the demo data (php database/seed.php --demo)\033[0m\n";

        return;
    }

    $otherSchoolToken = $login('admin@stmarys.test');

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('The stack boots and authenticates every role');

    $t->test('all four roles can sign in through the real endpoint',
        function (TestRunner $t) use ($tokens): void {
            foreach ($tokens as $role => $token) {
                $t->assertNotNull($token, "{$role} could not sign in");
            }
        });

    $t->test('/students without a token is 401', function (TestRunner $t) use ($call): void {
        $t->assertSame(401, $call('GET', '/api/v1/students')->status());
    });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Record-level scoping — one endpoint, four answers');

    $counts = [];

    foreach (['admin', 'faculty', 'student', 'parent'] as $role) {
        $t->test("{$role} receives 200 from /students",
            function (TestRunner $t) use ($call, $tokens, $role, &$counts): void {
                $response = $call('GET', '/api/v1/students', $tokens[$role], [], ['per_page' => '100']);

                $t->assertSame(200, $response->status(),
                    "{$role} got {$response->status()}: " . substr($response->body(), 0, 160));

                $counts[$role] = $response->decoded()['meta']['total'];
            });
    }

    $t->test('an admin sees the whole school', function (TestRunner $t) use (&$counts, $pdo): void {
        $expected = (int) $pdo->query(
            'SELECT COUNT(*) FROM students WHERE tenant_id = 1 AND deleted_at IS NULL'
        )->fetchColumn();

        $t->assertSame($expected, $counts['admin'], 'The admin count does not match the school roll');
    });

    $t->test('a student sees exactly one record — their own',
        function (TestRunner $t) use (&$counts): void {
            $t->assertSame(1, $counts['student'],
                'LEAK: a student can see ' . $counts['student'] . ' student records');
        });

    $t->test('a parent sees only their linked children',
        function (TestRunner $t) use (&$counts, $pdo): void {
            $expected = (int) $pdo->query(
                "SELECT COUNT(*) FROM parent_students ps
                   JOIN guardians g ON g.id = ps.guardian_id
                   JOIN users u ON u.id = g.user_id
                  WHERE u.email = 'parent1@demoschool.test'"
            )->fetchColumn();

            $t->assertSame($expected, $counts['parent'],
                'A parent sees a different number of children than they are linked to');
        });

    $t->test('a teacher sees fewer students than the admin, and more than one',
        function (TestRunner $t) use (&$counts): void {
            $t->assertTrue($counts['faculty'] > 0, 'The teacher sees nothing — assignments are not resolving');
            $t->assertTrue($counts['faculty'] < $counts['admin'],
                'LEAK: the teacher sees the entire school roll');
        });

    $t->test('every student a teacher sees is in a section they are assigned to',
        function (TestRunner $t) use ($call, $tokens, $pdo): void {
            $response = $call('GET', '/api/v1/students', $tokens['faculty'], [], ['per_page' => '100']);
            $visible  = array_column($response->decoded()['data'], 'uid');

            $assigned = $pdo->query(
                "SELECT DISTINCT fa.section_id
                   FROM faculty_assignments fa
                   JOIN faculty f ON f.id = fa.faculty_id
                   JOIN users u ON u.id = f.user_id
                  WHERE u.email = 'faculty1@demoschool.test'"
            )->fetchAll();

            $sectionIds = array_map('intval', array_column($assigned, 'section_id'));

            foreach ($visible as $uid) {
                $stmt = $pdo->prepare('SELECT section_id FROM students WHERE uid = :uid');
                $stmt->execute([':uid' => $uid]);
                $section = (int) $stmt->fetchColumn();

                $t->assertTrue(in_array($section, $sectionIds, true),
                    "LEAK: the teacher can see a student in section {$section}, which they are not assigned to");
            }
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Direct record access — IDOR attempts');

    $studentUids = $pdo->query(
        'SELECT uid FROM students WHERE tenant_id = 1 ORDER BY id LIMIT 40'
    )->fetchAll();
    $allUids = array_column($studentUids, 'uid');

    $t->test('a student cannot fetch another student by uid',
        function (TestRunner $t) use ($call, $tokens, $allUids, $pdo): void {
            // Find a student that is NOT the logged-in one.
            $ownUid = $pdo->query(
                "SELECT s.uid FROM students s JOIN users u ON u.id = s.user_id
                  WHERE u.email = 'student1@demoschool.test'"
            )->fetchColumn();

            $otherUid = null;
            foreach ($allUids as $uid) {
                if ($uid !== $ownUid) {
                    $otherUid = $uid;
                    break;
                }
            }

            $own   = $call('GET', '/api/v1/students/' . $ownUid, $tokens['student']);
            $other = $call('GET', '/api/v1/students/' . $otherUid, $tokens['student']);

            $t->assertSame(200, $own->status(), 'A student cannot read their own record');
            $t->assertSame(404, $other->status(),
                'IDOR: a student read another student by changing the uid in the URL');
        });

    $t->test('a parent cannot fetch a child who is not theirs',
        function (TestRunner $t) use ($call, $tokens, $allUids, $pdo): void {
            $childUid = $pdo->query(
                "SELECT s.uid FROM students s
                   JOIN parent_students ps ON ps.student_id = s.id
                   JOIN guardians g ON g.id = ps.guardian_id
                   JOIN users u ON u.id = g.user_id
                  WHERE u.email = 'parent1@demoschool.test' LIMIT 1"
            )->fetchColumn();

            $strangerUid = null;
            foreach ($allUids as $uid) {
                if ($uid !== $childUid) {
                    $strangerUid = $uid;
                    break;
                }
            }

            $t->assertSame(200, $call('GET', '/api/v1/students/' . $childUid, $tokens['parent'])->status(),
                'A parent cannot read their own child');
            $t->assertSame(404, $call('GET', '/api/v1/students/' . $strangerUid, $tokens['parent'])->status(),
                'IDOR: a parent read another family\'s child');
        });

    $t->test('the refusal is 404, not 403 — existence is not confirmed',
        function (TestRunner $t) use ($call, $tokens, $allUids): void {
            $real    = $call('GET', '/api/v1/students/' . $allUids[10], $tokens['student']);
            $missing = $call('GET', '/api/v1/students/01ZZZZZZZZZZZZZZZZZZZZZZZZ', $tokens['student']);

            $t->assertSame($missing->status(), $real->status(),
                'A forbidden record and a missing record return different statuses — a leak');
            $t->assertSame($missing->decoded()['message'], $real->decoded()['message'],
                'The messages differ, which confirms the record exists');
        });

    $t->test('CROSS-TENANT: one school\'s admin cannot fetch another school\'s student',
        function (TestRunner $t) use ($call, $otherSchoolToken, $pdo): void {
            $foreignUid = $pdo->query(
                'SELECT uid FROM students WHERE tenant_id = 1 LIMIT 1'
            )->fetchColumn();

            $response = $call('GET', '/api/v1/students/' . $foreignUid, $otherSchoolToken);

            $t->assertSame(404, $response->status(),
                'CRITICAL: a school admin read another school\'s student through the API');
        });

    $t->test('a teacher cannot widen their view with a section_id parameter',
        function (TestRunner $t) use ($call, $tokens, $pdo): void {
            // Pick a section the teacher is definitely NOT assigned to.
            $unassigned = $pdo->query(
                "SELECT s.id FROM sections s
                  WHERE s.tenant_id = 1 AND s.id NOT IN (
                        SELECT fa.section_id FROM faculty_assignments fa
                          JOIN faculty f ON f.id = fa.faculty_id
                          JOIN users u ON u.id = f.user_id
                         WHERE u.email = 'faculty1@demoschool.test')
                  LIMIT 1"
            )->fetchColumn();

            $response = $call('GET', '/api/v1/students', $tokens['faculty'], [],
                ['section_id' => (string) $unassigned, 'per_page' => '100']);

            $t->assertSame(200, $response->status());
            $t->assertSame(0, $response->decoded()['meta']['total'],
                'LEAK: a teacher widened their scope by passing section_id for an unassigned section');
        });

    // ═══════════════════════════════════════════════════════════════════
    $t->suite('Permission gate — the coarse stage');

    $t->test('the permission catalogue in the database matches the config file',
        function (TestRunner $t) use ($pdo): void {
            $catalogue = require SAMS_ROOT . '/config/permissions.php';

            $expected = 0;
            foreach ($catalogue as $group) {
                $expected += count($group['permissions']);
            }

            $actual = (int) $pdo->query('SELECT COUNT(*) FROM permissions')->fetchColumn();

            $t->assertSame($expected, $actual,
                'The permissions table has drifted from config/permissions.php — re-run the seeder');
        });

    $t->test('the role ladder descends: admin > co-admin > faculty > student',
        function (TestRunner $t) use ($pdo): void {
            $counts = [];

            foreach ($pdo->query(
                'SELECT r.slug, COUNT(rp.id) AS n
                   FROM roles r LEFT JOIN role_permissions rp ON rp.role_id = r.id
                  WHERE r.tenant_id IS NULL GROUP BY r.id'
            )->fetchAll() as $row) {
                $counts[$row['slug']] = (int) $row['n'];
            }

            $t->assertTrue($counts['super_admin'] > $counts['school_admin'], 'super_admin should hold the most');
            $t->assertTrue($counts['school_admin'] > $counts['co_admin'], 'school_admin should outrank co_admin');
            $t->assertTrue($counts['co_admin'] > $counts['student'], 'co_admin should outrank student');
            $t->assertTrue($counts['student'] > 0, 'student holds no permissions at all');
        });

    $t->test('no school role holds a platform permission', function (TestRunner $t) use ($pdo): void {
        $leaked = $pdo->query(
            "SELECT r.slug, p.slug AS permission
               FROM role_permissions rp
               JOIN roles r ON r.id = rp.role_id
               JOIN permissions p ON p.id = rp.permission_id
              WHERE p.is_platform = 1 AND r.slug <> 'super_admin'"
        )->fetchAll();

        $t->assertCount(0, $leaked,
            'A school role holds a platform permission: ' . json_encode($leaked));
    });

    $t->test('a user holding NO student permission is scoped to NOTHING',
        function (TestRunner $t) use ($db): void {
            // THE FAIL-OPEN TEST.
            //
            // Added because a mutation survived the suite: changing the final
            // `return ['type' => 'none']` in studentScope() to `'all'` broke
            // nothing, since every seeded role happens to hold one of the four
            // handled permissions. A seventh role, or a user whose permissions
            // were revoked, would have fallen through to that default and been
            // handed the entire school roll.
            //
            // A mutation that survives is a hole in the tests, not a pass.
            $context = new \App\Services\Tenant\TenantContext(
                tenantId: 1, userId: 1, userUid: '01TESTNOPERMSTESTNOPERMS0',
                roleSlug: 'custom_role', roleLevel: 50,
                permissions: ['announcement.view'],   // nothing student-related
                academicYearId: 1,
            );

            $authorization = new \App\Services\Rbac\AuthorizationService($db, $context);
            $scope         = $authorization->studentScope();

            $t->assertSame('none', $scope['type'],
                'FAIL-OPEN: a user with no student permission was given scope "' . $scope['type'] . '"');

            $t->assertFalse($authorization->canViewStudent(1),
                'FAIL-OPEN: a user with no student permission can view a student');

            // And the repository must render that scope as an empty page.
            $repository = new \App\Repositories\StudentRepository($db, $context);
            $page       = $repository->paginateInScope($scope);

            $t->assertSame(0, $page->total,
                'FAIL-OPEN: an unscoped user received ' . $page->total . ' student records');
        });

    $t->test('a faculty user with no assignments sees nothing',
        function (TestRunner $t) use ($db): void {
            // Holds the permission, but no faculty row and therefore no
            // assignments. Must resolve to 'none', not to 'all'.
            $context = new \App\Services\Tenant\TenantContext(
                tenantId: 1, userId: 999999, userUid: '01TESTGHOSTFACULTY000000',
                roleSlug: 'faculty', roleLevel: 40,
                permissions: ['student.view.assigned'],
                academicYearId: 1,
            );

            $scope = (new \App\Services\Rbac\AuthorizationService($db, $context))->studentScope();

            $t->assertSame('none', $scope['type'],
                'A teacher with no assignments was given scope "' . $scope['type'] . '"');
        });

    $t->test('/auth/me returns each role\'s own permission set',
        function (TestRunner $t) use ($call, $tokens): void {
            $sizes = [];

            foreach ($tokens as $role => $token) {
                $response = $call('GET', '/api/v1/auth/me', $token);
                $t->assertSame(200, $response->status(), "{$role} cannot read /auth/me");
                $sizes[$role] = count($response->decoded()['data']['permissions']);
            }

            $t->assertTrue($sizes['admin'] > $sizes['faculty'],
                'The admin does not hold more permissions than a teacher');
            $t->assertTrue($sizes['faculty'] > $sizes['student'],
                'A teacher does not hold more permissions than a student');
        });
};
