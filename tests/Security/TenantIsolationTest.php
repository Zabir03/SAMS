<?php

declare(strict_types=1);

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * TENANT ISOLATION — THE TESTS THAT GATE EVERY RELEASE.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * These run against the REAL seeded database with TWO schools, because
 * isolation cannot be tested with one tenant: every query trivially "passes"
 * when there is no other school's data to leak.
 *
 * A failure here is not a bug to triage later. It is a stop-ship.
 */

use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Exceptions\NotFoundException;
use App\Exceptions\TenantViolationException;
use App\Repositories\BaseRepository;
use App\Services\Tenant\TenantContext;

/** A concrete repository so the abstract base can be exercised. */
final class StudentTestRepository extends BaseRepository
{
    protected string $table   = 'students';
    protected array $filterable = ['class_id', 'section_id', 'status', 'academic_year_id'];
    protected array $sortable   = ['created_at', 'admission_no', 'roll_no'];
    protected array $searchable = ['admission_no'];
    protected array $fillable   = ['uid', 'user_id', 'admission_no', 'roll_no', 'academic_year_id',
                                   'class_id', 'section_id', 'stream_id', 'admission_date', 'status'];

    /** Exercises the rawScoped() guard. */
    public function countByStatusUnsafe(): array
    {
        return $this->rawScoped('SELECT status, COUNT(*) AS n FROM students WHERE tenant_id = :tenant_id GROUP BY status');
    }

    /** Deliberately forgets the scope — must be REFUSED by rawScoped(). */
    public function forgetfulQuery(): array
    {
        return $this->rawScoped('SELECT * FROM students LIMIT 5');
    }
}

return static function (TestRunner $t): void {

    Env::load(SAMS_ROOT . '/.env');
    Config::load(SAMS_ROOT . '/config');

    $db  = new Database(Config::get('database', []));
    $pdo = $db->read();

    // Resolve the two seeded tenants and one record from each.
    $tenants = $pdo->query('SELECT id, code FROM tenants ORDER BY id')->fetchAll();

    if (count($tenants) < 2) {
        echo "\n  \033[33mSKIPPED: tenant isolation tests need two seeded schools.\033[0m\n";
        echo "  Run: php database/seed.php --demo\n";

        return;
    }

    $tenantA = (int) $tenants[0]['id'];
    $tenantB = (int) $tenants[1]['id'];

    $studentA = $pdo->query("SELECT id, uid, admission_no FROM students WHERE tenant_id = {$tenantA} LIMIT 1")->fetch();
    $studentB = $pdo->query("SELECT id, uid, admission_no FROM students WHERE tenant_id = {$tenantB} LIMIT 1")->fetch();

    $contextFor = static fn(int $tenantId): TenantContext => new TenantContext(
        tenantId: $tenantId,
        userId: 1,
        userUid: '01TESTUSERTESTUSERTESTUS',
        roleSlug: 'school_admin',
        roleLevel: 10,
        permissions: ['student.view', 'student.update'],
    );

    $repoA = new StudentTestRepository($db, $contextFor($tenantA));
    $repoB = new StudentTestRepository($db, $contextFor($tenantB));

    // ───────────────────────────────────────────────────────────────────
    $t->suite('Tenant isolation — reads');

    $t->test('a repository finds its own tenant\'s record', function (TestRunner $t) use ($repoA, $studentA): void {
        $found = $repoA->find((int) $studentA['id']);
        $t->assertNotNull($found, 'Tenant A could not read its own student');
        $t->assertSame($studentA['admission_no'], $found['admission_no']);
    });

    $t->test('find() returns null for another tenant\'s record', function (TestRunner $t) use ($repoA, $studentB): void {
        $t->assertNull($repoA->find((int) $studentB['id']),
            'LEAK: Tenant A read a Tenant B student by internal id');
    });

    $t->test('findByUid() returns null for another tenant\'s ULID', function (TestRunner $t) use ($repoA, $studentB): void {
        $t->assertNull($repoA->findByUid($studentB['uid']),
            'LEAK: Tenant A read a Tenant B student by public uid');
    });

    $t->test('findByUidOrFail() throws 404 — not 403 — for a foreign record',
        function (TestRunner $t) use ($repoA, $studentB): void {
            $t->assertThrows(NotFoundException::class, static fn() => $repoA->findByUidOrFail($studentB['uid']));
        });

    $t->test('the 404 message is identical for missing and foreign records',
        function (TestRunner $t) use ($repoA, $studentB): void {
            $missing = null;
            $foreign = null;

            try { $repoA->findByUidOrFail('01ZZZZZZZZZZZZZZZZZZZZZZZZ'); } catch (NotFoundException $e) { $missing = $e->getMessage(); }
            try { $repoA->findByUidOrFail($studentB['uid']); }            catch (NotFoundException $e) { $foreign = $e->getMessage(); }

            $t->assertSame($missing, $foreign,
                'LEAK: the error message differs, which confirms the record exists elsewhere');
        });

    $t->test('paginate() never returns another tenant\'s rows',
        function (TestRunner $t) use ($repoA, $tenantA, $pdo): void {
            $page  = $repoA->paginate([], 1, 100);
            $ids   = array_column($page->items, 'tenant_id');
            $other = array_filter($ids, static fn($id): bool => (int) $id !== $tenantA);

            $t->assertCount(0, $other, 'LEAK: a list endpoint returned foreign rows');

            $expected = (int) $pdo->query("SELECT COUNT(*) FROM students WHERE tenant_id = {$tenantA} AND deleted_at IS NULL")->fetchColumn();
            $t->assertSame($expected, $page->total, 'Total count crossed the tenant boundary');
        });

    $t->test('the two tenants see different row counts', function (TestRunner $t) use ($repoA, $repoB): void {
        $a = $repoA->count();
        $b = $repoB->count();

        $t->assertTrue($a > 0 && $b > 0, 'Both tenants should have students');
        $t->assertFalse($a === $repoA->count([]) && $a === $b && $a === 70,
            'Both repositories returned the whole table — scoping is not applied');
    });

    // ───────────────────────────────────────────────────────────────────
    $t->suite('Tenant isolation — writes');

    $t->test('update() on a foreign record affects zero rows',
        function (TestRunner $t) use ($repoA, $studentB): void {
            $affected = $repoA->update((int) $studentB['id'], ['roll_no' => 999]);
            $t->assertSame(0, $affected, 'LEAK: Tenant A modified a Tenant B student');
        });

    $t->test('updateOrFail() on a foreign record throws 404',
        function (TestRunner $t) use ($repoA, $studentB): void {
            $t->assertThrows(NotFoundException::class,
                static fn() => $repoA->updateOrFail((int) $studentB['id'], ['roll_no' => 999]));
        });

    $t->test('the foreign record was genuinely not modified',
        function (TestRunner $t) use ($repoB, $studentB): void {
            $after = $repoB->find((int) $studentB['id']);
            $t->assertNotNull($after);
            $t->assertFalse((int) $after['roll_no'] === 999,
                'LEAK: the write actually landed on the other tenant\'s row');
        });

    $t->test('softDelete() on a foreign record affects zero rows',
        function (TestRunner $t) use ($repoA, $studentB): void {
            $t->assertSame(0, $repoA->softDelete((int) $studentB['id']),
                'LEAK: Tenant A deleted a Tenant B student');
        });

    $t->test('a client-supplied tenant_id in the payload is ignored',
        function (TestRunner $t) use ($repoA, $studentA, $tenantA, $tenantB, $pdo): void {
            // The attack: send tenant_id in the request body and hope it is
            // spread into the UPDATE.
            $repoA->update((int) $studentA['id'], ['roll_no' => 77, 'tenant_id' => $tenantB]);

            $row = $pdo->query("SELECT tenant_id FROM students WHERE id = {$studentA['id']}")->fetch();
            $t->assertSame($tenantA, (int) $row['tenant_id'],
                'CRITICAL: a record was moved between tenants by a request payload');
        });

    // ───────────────────────────────────────────────────────────────────
    $t->suite('Injection and mass-assignment guards');

    $t->test('an unknown filter column is rejected, not ignored',
        function (TestRunner $t) use ($repoA): void {
            // Ignoring it would return MORE rows than asked for — a filter that
            // silently does nothing is worse than an error.
            $t->assertThrows(InvalidArgumentException::class,
                static fn() => $repoA->paginate(['password_hash' => 'x']));
        });

    $t->test('an injection attempt through a sort parameter is rejected',
        function (TestRunner $t) use ($repoA): void {
            $t->assertThrows(InvalidArgumentException::class,
                static fn() => $repoA->paginate([], 1, 20, 'id; DROP TABLE students'));
        });

    $t->test('an injection attempt through a filter key is rejected',
        function (TestRunner $t) use ($repoA): void {
            $t->assertThrows(InvalidArgumentException::class,
                static fn() => $repoA->paginate(['class_id` = 1 OR `1' => 1]));
        });

    $t->test('a non-fillable column cannot be mass-assigned',
        function (TestRunner $t) use ($repoA, $studentA, $pdo): void {
            $before = $pdo->query("SELECT tenant_id, created_at FROM students WHERE id = {$studentA['id']}")->fetch();

            $repoA->update((int) $studentA['id'], [
                'roll_no'    => 5,
                'created_at' => '1999-01-01 00:00:00',   // not fillable
                'id'         => 99999,                   // never updatable
            ]);

            $after = $pdo->query("SELECT tenant_id, created_at FROM students WHERE id = {$studentA['id']}")->fetch();
            $t->assertSame($before['created_at'], $after['created_at'],
                'A protected column was overwritten by mass assignment');
        });

    $t->test('a LIKE wildcard in a search term is escaped',
        function (TestRunner $t) use ($repoA): void {
            // Searching for "%" must not match every row.
            $all      = $repoA->count();
            $wildcard = $repoA->paginate([], 1, 100, null, '%');

            $t->assertFalse($wildcard->total === $all && $all > 0,
                'An unescaped LIKE wildcard matched the entire table');
        });

    // ───────────────────────────────────────────────────────────────────
    $t->suite('The rawScoped() escape hatch');

    $t->test('a scoped raw query works and stays inside the tenant',
        function (TestRunner $t) use ($repoA, $repoB): void {
            $a = array_sum(array_column($repoA->countByStatusUnsafe(), 'n'));
            $b = array_sum(array_column($repoB->countByStatusUnsafe(), 'n'));

            $t->assertTrue($a > 0 && $b > 0);
            $t->assertFalse($a === $b && $a === 70, 'rawScoped returned the whole table');
        });

    $t->test('a raw query with no tenant_id reference is REFUSED',
        function (TestRunner $t) use ($repoA): void {
            $t->assertThrows(TenantViolationException::class,
                static fn() => $repoA->forgetfulQuery(),
                'rawScoped() allowed an unscoped query through');
        });

    // ───────────────────────────────────────────────────────────────────
    $t->suite('TenantContext');

    $t->test('a platform context refuses to produce a tenant id',
        function (TestRunner $t): void {
            $platform = new TenantContext(null, 1, '01X', 'super_admin', 0, []);

            $t->assertTrue($platform->isPlatform());
            // Returning null here would let a NULL spread into a WHERE clause.
            $t->assertThrows(TenantViolationException::class, static fn() => $platform->id());
        });

    $t->test('assertOwns() rejects a foreign row', function (TestRunner $t) use ($tenantA, $tenantB): void {
        $context = new TenantContext($tenantA, 1, '01X', 'school_admin', 10, []);

        $context->assertOwns($tenantA);   // must not throw
        $t->assertThrows(TenantViolationException::class,
            static fn() => $context->assertOwns($tenantB, 'student'));
    });

    $t->test('permissions are checked exactly, not by prefix', function (TestRunner $t): void {
        $context = new TenantContext(1, 1, '01X', 'faculty', 40, ['attendance.view.assigned']);

        $t->assertTrue($context->can('attendance.view.assigned'));
        // 'attendance.view' is a WIDER permission. Prefix matching would grant
        // whole-school visibility to a teacher scoped to their own classes.
        $t->assertFalse($context->can('attendance.view'));
        $t->assertFalse($context->can('attendance.mark'));
    });
};
