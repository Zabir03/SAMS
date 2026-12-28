<?php

declare(strict_types=1);

/**
 * Creates the six system roles and attaches their default permissions.
 *
 * System roles have tenant_id = NULL — they are shared by every school. A
 * school customising its Co-admin role creates a tenant-scoped COPY rather than
 * editing the shared row, which is handled in RoleService, not here.
 *
 * Runs AFTER PermissionSeeder, and validates that every permission slug named
 * in config/roles.php actually exists. A typo like 'attendence.mark' would
 * otherwise silently grant nothing, and you would find out when a teacher
 * cannot mark attendance.
 */
final class RoleSeeder extends Seeder
{
    public function name(): string
    {
        return 'Roles and role permissions';
    }

    public function run(): void
    {
        $roles = require dirname(__DIR__, 2) . '/config/roles.php';

        $permissionIds = [];
        foreach ($this->rows('SELECT id, slug, is_platform FROM permissions') as $row) {
            $permissionIds[$row['slug']] = ['id' => (int) $row['id'], 'platform' => (bool) $row['is_platform']];
        }

        if ($permissionIds === []) {
            throw new RuntimeException('No permissions in the database. Run PermissionSeeder first.');
        }

        foreach ($roles as $slug => $role) {
            $roleId = $this->upsertRole($slug, $role);
            $this->attachPermissions($roleId, $slug, $role, $permissionIds);
        }

        $this->say(count($roles) . ' system roles seeded', 'ok');
    }

    private function upsertRole(string $slug, array $role): int
    {
        // ON DUPLICATE KEY against uq_roles_tenant_slug (tenant_id, slug).
        // NOTE: MySQL treats NULL tenant_id values as distinct in a unique key,
        // so the ON DUPLICATE clause will NOT fire for system roles. We check
        // for the existing row explicitly instead — the exact NULL-in-unique-key
        // trap the schema notes warn about, showing up in real code.
        $existing = $this->scalar(
            'SELECT id FROM roles WHERE tenant_id IS NULL AND slug = :slug LIMIT 1',
            [':slug' => $slug]
        );

        if ($existing !== null) {
            $this->exec(
                'UPDATE roles SET name = :name, description = :description, level = :level,
                        is_system = :is_system, is_editable = :is_editable
                 WHERE id = :id',
                [
                    ':name'        => $role['name'],
                    ':description' => $role['description'],
                    ':level'       => $role['level'],
                    ':is_system'   => $role['is_system'] ? 1 : 0,
                    ':is_editable' => $role['is_editable'] ? 1 : 0,
                    ':id'          => (int) $existing,
                ]
            );

            return (int) $existing;
        }

        $this->exec(
            'INSERT INTO roles (uid, tenant_id, name, slug, description, level, is_system, is_editable)
             VALUES (:uid, NULL, :name, :slug, :description, :level, :is_system, :is_editable)',
            [
                ':uid'         => $this->uid(),
                ':name'        => $role['name'],
                ':slug'        => $slug,
                ':description' => $role['description'],
                ':level'       => $role['level'],
                ':is_system'   => $role['is_system'] ? 1 : 0,
                ':is_editable' => $role['is_editable'] ? 1 : 0,
            ]
        );

        return (int) $this->db->lastInsertId();
    }

    private function attachPermissions(int $roleId, string $roleSlug, array $role, array $permissionIds): void
    {
        $wanted = $role['permissions'] === '*'
            ? array_keys($permissionIds)
            : $role['permissions'];

        $unknown = array_diff($wanted, array_keys($permissionIds));
        if ($unknown !== []) {
            throw new RuntimeException(
                "Role '{$roleSlug}' in config/roles.php references permissions that do not exist "
                . 'in config/permissions.php: ' . implode(', ', $unknown)
            );
        }

        // A non-super-admin role must never hold a platform permission, even if
        // someone adds one to the config by mistake.
        if ($roleSlug !== 'super_admin') {
            foreach ($wanted as $slug) {
                if ($permissionIds[$slug]['platform']) {
                    throw new RuntimeException(
                        "Role '{$roleSlug}' cannot hold the platform permission '{$slug}'."
                    );
                }
            }
        }

        // Replace the whole set, so removing a permission from the config
        // actually removes it from the role.
        $this->exec('DELETE FROM role_permissions WHERE role_id = :id', [':id' => $roleId]);

        $insert = $this->db->prepare(
            'INSERT INTO role_permissions (role_id, permission_id, tenant_id)
             VALUES (:role_id, :permission_id, NULL)'
        );

        foreach ($wanted as $slug) {
            $insert->execute([
                ':role_id'       => $roleId,
                ':permission_id' => $permissionIds[$slug]['id'],
            ]);
        }
    }
}
