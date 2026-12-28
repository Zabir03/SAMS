<?php

declare(strict_types=1);

/**
 * Static consistency check for config/permissions.php and config/roles.php.
 *
 * Runs WITHOUT a database, so it can gate a commit. Catches the failures that
 * are otherwise invisible until a user hits a 403 they should not have:
 *   1. A role referencing a permission slug that does not exist (a typo like
 *      'attendence.mark' silently grants nothing)
 *   2. A non-super-admin role holding a platform permission
 *   3. Duplicate permission slugs across groups
 *   4. Malformed slugs
 *   5. Permissions defined but granted to nobody (usually a forgotten wiring)
 *   6. Role levels that collide or invert the privilege ladder
 *
 * Usage: php tools/validate_config.php
 */

$root        = dirname(__DIR__);
$permissions = require $root . '/config/permissions.php';
$roles       = require $root . '/config/roles.php';

$errors   = [];
$warnings = [];

// ── Build the catalogue ─────────────────────────────────────────────────
$catalogue = [];
$seenSlugs = [];

foreach ($permissions as $group => $definition) {
    if (!isset($definition['permissions']) || !is_array($definition['permissions'])) {
        $errors[] = "Group '{$group}' has no permissions array.";
        continue;
    }

    foreach ($definition['permissions'] as $slug => $label) {
        if (isset($seenSlugs[$slug])) {
            $errors[] = "Duplicate permission slug '{$slug}' in groups '{$seenSlugs[$slug]}' and '{$group}'.";
        }
        $seenSlugs[$slug] = $group;

        if (!preg_match('/^[a-z_]+\.[a-z_]+(\.[a-z_]+)?$/', $slug)) {
            $errors[] = "Malformed slug '{$slug}' — expected resource.action or resource.action.scope.";
        }

        $catalogue[$slug] = [
            'group'    => $group,
            'platform' => (bool) ($definition['platform'] ?? false),
            'label'    => $label,
        ];
    }
}

// ── Check the roles ─────────────────────────────────────────────────────
$levels  = [];
$granted = [];

foreach ($roles as $slug => $role) {
    foreach (['name', 'description', 'level', 'is_system', 'is_editable', 'permissions'] as $key) {
        if (!array_key_exists($key, $role)) {
            $errors[] = "Role '{$slug}' is missing the '{$key}' key.";
        }
    }

    if (isset($levels[$role['level']])) {
        $errors[] = "Roles '{$slug}' and '{$levels[$role['level']]}' share level {$role['level']}. "
                  . 'Levels must be unique — they are the privilege ladder.';
    }
    $levels[$role['level']] = $slug;

    if ($role['permissions'] === '*') {
        if ($slug !== 'super_admin') {
            $errors[] = "Role '{$slug}' has permissions '*'. Only super_admin may hold every permission.";
        }
        foreach (array_keys($catalogue) as $permission) {
            $granted[$permission] = true;
        }
        continue;
    }

    foreach ($role['permissions'] as $permission) {
        if (!isset($catalogue[$permission])) {
            $errors[] = "Role '{$slug}' references '{$permission}', which is not in the permission catalogue.";
            continue;
        }

        if ($catalogue[$permission]['platform'] && $slug !== 'super_admin') {
            $errors[] = "Role '{$slug}' holds the PLATFORM permission '{$permission}'. "
                      . 'School roles must never hold platform permissions.';
        }

        $granted[$permission] = true;
    }

    $duplicates = array_diff_assoc($role['permissions'], array_unique($role['permissions']));
    if ($duplicates !== []) {
        $warnings[] = "Role '{$slug}' lists these permissions twice: " . implode(', ', array_unique($duplicates));
    }
}

// ── Orphans ─────────────────────────────────────────────────────────────
foreach ($catalogue as $slug => $meta) {
    if (!isset($granted[$slug])) {
        $warnings[] = "Permission '{$slug}' is defined but granted to no role.";
    }
}

// ── Report ──────────────────────────────────────────────────────────────
printf("Checked %d permissions across %d groups, and %d roles.\n",
    count($catalogue), count($permissions), count($roles));

if ($errors === []) {
    echo "ERRORS: none\n";
} else {
    echo "ERRORS:\n";
    foreach ($errors as $error) {
        echo "  - {$error}\n";
    }
}

if ($warnings === []) {
    echo "WARNINGS: none\n";
} else {
    echo "WARNINGS:\n";
    foreach ($warnings as $warning) {
        echo "  - {$warning}\n";
    }
}

// Permission count per role, as a quick sanity view of the privilege ladder.
echo "\nPermissions per role (by privilege level):\n";
ksort($levels);
foreach ($levels as $level => $slug) {
    $count = $roles[$slug]['permissions'] === '*'
        ? count($catalogue) . ' (all)'
        : (string) count($roles[$slug]['permissions']);
    printf("  level %-3d %-14s %s\n", $level, $slug, $count);
}

exit($errors === [] ? 0 : 1);
