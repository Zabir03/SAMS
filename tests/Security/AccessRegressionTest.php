<?php

declare(strict_types=1);

use App\Core\Application;
use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\Request;
use App\Services\Auth\TenantAccessPolicy;

return static function (TestRunner $t): void {
    $t->suite('Tenant access policy');

    $t->test('suspended schools cannot write or generate reports', static function (TestRunner $t): void {
        $user = ['tenant_id' => 1, 'tenant_status' => 'suspended'];
        $t->assertTrue(TenantAccessPolicy::mayUseRoute($user, 'GET', '/api/v1/students'));
        $t->assertFalse(TenantAccessPolicy::mayUseRoute($user, 'POST', '/api/v1/attendance/mark'));
        $t->assertFalse(TenantAccessPolicy::mayUseRoute($user, 'GET', '/api/v1/reports/monthly-register'));
        $t->assertTrue(TenantAccessPolicy::mayUseRoute($user, 'POST', '/api/v1/auth/logout-all'));
    });

    $t->test('inactive schools cannot use protected routes', static function (TestRunner $t): void {
        foreach (['registered', 'archived', 'rejected', null] as $status) {
            $t->assertFalse(TenantAccessPolicy::mayUseRoute(
                ['tenant_id' => 1, 'tenant_status' => $status], 'GET', '/api/v1/students'
            ));
        }
    });

    // These integration checks require a disposable database seeded with
    // both demo schools, just like the other security suites.
    Env::load(SAMS_ROOT . '/.env');
    Config::load(SAMS_ROOT . '/config');
    $db = new Database(Config::get('database', []));
    $pdo = $db->write();

    $call = static function (string $method, string $path, array $body = [],
                             ?string $token = null, array $headers = [], array $query = []) {
        $app = new Application(SAMS_ROOT);
        $app->loadRoutes(SAMS_ROOT . '/routes/api.php');
        if ($token !== null) {
            $headers['authorization'] = 'Bearer ' . $token;
        }
        return $app->handle(Request::make($method, $path, $body, $query, $headers));
    };

    $pdo->exec("DELETE FROM rate_limits WHERE bucket_key LIKE 'login:%'");
    $login = $call('POST', '/api/v1/auth/login', [
        'identifier' => 'parent1@demoschool.test',
        'password' => 'Demo@Pass123',
    ], null, ['x-sams-token-delivery' => 'body']);
    if ($login->status() !== 200) {
        throw new RuntimeException('Security regression tests require the seeded demo accounts.');
    }
    $tokens = $login->decoded()['data'];

    $t->suite('Attendance history scope');
    $t->test('a parent cannot read an unrelated student correction history',
        static function (TestRunner $t) use ($pdo, $call, $tokens): void {
            $stmt = $pdo->query(
                "SELECT r.uid FROM attendance_records r
                  JOIN users u ON u.tenant_id = r.tenant_id
                  JOIN guardians g ON g.user_id = u.id AND g.tenant_id = u.tenant_id
                 WHERE u.email = 'parent1@demoschool.test'
                   AND NOT EXISTS (
                       SELECT 1 FROM parent_students ps
                        WHERE ps.tenant_id = r.tenant_id AND ps.guardian_id = g.id
                          AND ps.student_id = r.student_id
                   ) LIMIT 1"
            );
            $uid = $stmt->fetchColumn();
            $t->assertNotNull($uid === false ? null : $uid, 'Seed an unrelated attendance record first.');
            $response = $call('GET', '/api/v1/attendance/records/' . $uid . '/history',
                [], $tokens['access_token']);
            $t->assertSame(404, $response->status());
        });
    $t->suite('MFA enforcement');
    $t->test('MFA-enabled accounts cannot obtain or use an unchallenged session',
        static function (TestRunner $t) use ($pdo, $call, $tokens): void {
            $stmt = $pdo->prepare('SELECT id, two_factor_enabled FROM users WHERE email = :email LIMIT 1');
            $stmt->execute([':email' => 'parent1@demoschool.test']);
            $user = $stmt->fetch();
            $t->assertNotNull($user ?: null);
            $update = $pdo->prepare('UPDATE users SET two_factor_enabled = :enabled WHERE id = :id');
            $update->execute([':enabled' => 1, ':id' => $user['id']]);
            try {
                $login = $call('POST', '/api/v1/auth/login', [
                    'identifier' => 'parent1@demoschool.test', 'password' => 'Demo@Pass123',
                ]);
                $t->assertSame(401, $login->status());
                $me = $call('GET', '/api/v1/auth/me', [], $tokens['access_token']);
                $t->assertSame(401, $me->status());
            } finally {
                $update->execute([':enabled' => $user['two_factor_enabled'], ':id' => $user['id']]);
            }
        });

    $t->suite('Assigned report scope');
    $t->test('faculty defaulters contain only assigned sections',
        static function (TestRunner $t) use ($pdo, $call): void {
            $login = $call('POST', '/api/v1/auth/login', [
                'identifier' => 'faculty1@demoschool.test', 'password' => 'Demo@Pass123',
            ]);
            $t->assertSame(200, $login->status());
            $token = $login->decoded()['data']['access_token'];
            $response = $call('GET', '/api/v1/attendance/defaulters', [], $token, [], ['threshold' => '101']);
            $t->assertSame(200, $response->status());
            $allowed = $pdo->query(
                "SELECT c.name AS class_name, s.name AS section_name
                   FROM faculty_assignments fa
                   JOIN faculty f ON f.id = fa.faculty_id AND f.tenant_id = fa.tenant_id
                   JOIN users u ON u.id = f.user_id AND u.tenant_id = f.tenant_id
                   JOIN sections s ON s.id = fa.section_id AND s.tenant_id = fa.tenant_id
                   JOIN classes c ON c.id = fa.class_id AND c.tenant_id = fa.tenant_id
                  WHERE u.email = 'faculty1@demoschool.test' AND fa.is_active = 1"
            )->fetchAll();
            $rows = $response->decoded()['data'];
            $t->assertTrue(count($rows) > 0, 'Seed assigned attendance records first.');
            foreach ($rows as $row) {
                $matches = array_filter($allowed, static fn(array $section): bool =>
                    $section['class_name'] === $row['class_name']
                    && $section['section_name'] === $row['section_name']);
                $t->assertTrue($matches !== [], 'A defaulter was returned outside assigned sections.');
            }
        });

    $t->suite('Refresh token replay');
    $t->test('replay revokes the replacement refresh token', static function (TestRunner $t) use ($call, $tokens): void {
        $first = $call('POST', '/api/v1/auth/refresh', ['refresh_token' => $tokens['refresh_token']]);
        $t->assertSame(200, $first->status());
        $replacement = $first->decoded()['data']['refresh_token'];
        $replay = $call('POST', '/api/v1/auth/refresh', ['refresh_token' => $tokens['refresh_token']]);
        $t->assertSame(401, $replay->status());
        $next = $call('POST', '/api/v1/auth/refresh', ['refresh_token' => $replacement]);
        $t->assertSame(401, $next->status());
    });

};
