<?php

declare(strict_types=1);

/**
 * SEEDER RUNNER
 *
 *   php database/seed.php --production   Roles, permissions, plans, settings. Safe on a live server.
 *   php database/seed.php --superadmin   Create the first Super Admin (interactive)
 *   php database/seed.php --demo         Two demo schools with data. BLOCKED in production.
 *   php database/seed.php --all          Production seeders + super admin + demo (local setup)
 *
 * Order matters and is enforced here rather than left to the operator:
 * permissions before roles (roles reference permission slugs), plans before
 * demo data (demo subscriptions reference a plan).
 */

require __DIR__ . '/bootstrap.php';

foreach (glob(__DIR__ . '/seeders/Seeder.php') as $file) {
    require_once $file;
}
foreach (glob(__DIR__ . '/seeders/*Seeder.php') as $file) {
    require_once $file;
}

$flags = array_slice($argv, 1);

if ($flags === [] || in_array('--help', $flags, true)) {
    echo <<<TXT

    SAMS seeder

      php database/seed.php --production   Permissions, roles, plans, platform settings
      php database/seed.php --superadmin   Create the first Super Admin (asks for a password)
      php database/seed.php --demo         Two demo schools (refused when APP_ENV=production)
      php database/seed.php --all          All of the above, for local setup

    Every seeder is idempotent — running it twice is safe.


    TXT;
    exit(0);
}

$isProduction = ($env['APP_ENV'] ?? 'production') === 'production';
$wantAll      = in_array('--all', $flags, true);

$db = sams_connect($env);

// The ledger must exist, otherwise the operator is seeding an empty schema and
// will get a wall of "table doesn't exist" errors instead of one clear message.
try {
    $applied = (int) $db->query('SELECT COUNT(*) FROM migrations')->fetchColumn();
} catch (PDOException) {
    sams_out('ERROR: no migrations table. Run `php database/migrate.php up` first.', 'error');
    exit(1);
}

if ($applied === 0) {
    sams_out('ERROR: no migrations applied yet. Run `php database/migrate.php up` first.', 'error');
    exit(1);
}

/** @var array<string,class-string<Seeder>> */
$queue = [];

if ($wantAll || in_array('--production', $flags, true)) {
    $queue['permissions'] = PermissionSeeder::class;
    $queue['roles']       = RoleSeeder::class;
    $queue['plans']       = PlanSeeder::class;
    $queue['settings']    = PlatformSettingSeeder::class;
}

if ($wantAll || in_array('--superadmin', $flags, true)) {
    $queue['superadmin'] = SuperAdminSeeder::class;
}

if ($wantAll || in_array('--demo', $flags, true)) {
    if ($isProduction) {
        sams_out('REFUSED: --demo creates accounts with a published password.', 'error');
        sams_out('         APP_ENV is production. This is not a warning you should bypass.', 'error');
        exit(1);
    }
    $queue['demo'] = DemoSeeder::class;
}

if ($queue === []) {
    sams_out('Nothing to do. Run with --help to see the options.', 'warn');
    exit(1);
}

sams_out('');
foreach ($queue as $seederClass) {
    /** @var Seeder $seeder */
    $seeder = new $seederClass($db);

    sams_out('  ' . $seeder->name(), 'bold');

    try {
        $seeder->run();
    } catch (Throwable $e) {
        sams_out('    FAILED: ' . $e->getMessage(), 'error');
        sams_out('');
        sams_out('  Nothing after this point was seeded. Fix the cause and re-run —', 'warn');
        sams_out('  seeders are idempotent, so completed work will not be duplicated.', 'warn');
        exit(1);
    }
}

sams_out('');
sams_out('  Seeding complete.', 'ok');

if (isset($queue['demo'])) {
    sams_out('  Remember: demo accounts share one password and must never reach production.', 'warn');
}

sams_out('');
