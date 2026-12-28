<?php

declare(strict_types=1);

/**
 * Mirrors config/permissions.php into the `permissions` table.
 *
 * The FILE is authoritative. This seeder makes the table match it, including
 * REMOVING rows for permissions that no longer exist in the file — otherwise a
 * deleted permission lingers in the database, stays attached to roles, and
 * keeps granting access nobody intended.
 */
final class PermissionSeeder extends Seeder
{
    public function name(): string
    {
        return 'Permissions';
    }

    public function run(): void
    {
        $catalogue = require dirname(__DIR__, 2) . '/config/permissions.php';

        $insert = $this->db->prepare(
            'INSERT INTO permissions (slug, resource, action, scope, group_name, label, description, is_platform)
             VALUES (:slug, :resource, :action, :scope, :group_name, :label, :description, :is_platform)
             ON DUPLICATE KEY UPDATE
                resource    = VALUES(resource),
                action      = VALUES(action),
                scope       = VALUES(scope),
                group_name  = VALUES(group_name),
                label       = VALUES(label),
                is_platform = VALUES(is_platform)'
        );

        $seen = [];

        foreach ($catalogue as $group => $definition) {
            $isPlatform = (bool) ($definition['platform'] ?? false);

            foreach ($definition['permissions'] as $slug => $label) {
                // student.view.assigned  ->  resource=student, action=view, scope=assigned
                $parts    = explode('.', $slug);
                $resource = $parts[0];
                $action   = $parts[1] ?? 'view';
                $scope    = $parts[2] ?? null;

                $insert->execute([
                    ':slug'        => $slug,
                    ':resource'    => $resource,
                    ':action'      => $action,
                    ':scope'       => $scope,
                    ':group_name'  => $group,
                    ':label'       => $label,
                    ':description' => $label,
                    ':is_platform' => $isPlatform ? 1 : 0,
                ]);

                $seen[] = $slug;
            }
        }

        $this->say(count($seen) . ' permissions synced', 'ok');
        $this->prune($seen);
    }

    /**
     * Delete database rows no longer present in the catalogue.
     *
     * role_permissions and user_permissions cascade on delete, so a removed
     * permission detaches itself from every role automatically. That is the
     * behaviour we want: deleting a permission from the file must actually
     * revoke it, not leave an orphan quietly granting access.
     */
    private function prune(array $seen): void
    {
        $current = array_column($this->rows('SELECT slug FROM permissions'), 'slug');
        $stale   = array_diff($current, $seen);

        if ($stale === []) {
            return;
        }

        $in     = implode(',', array_fill(0, count($stale), '?'));
        $removed = $this->exec("DELETE FROM permissions WHERE slug IN ({$in})", array_values($stale));

        $this->say("removed {$removed} permission(s) no longer in the catalogue: "
            . implode(', ', $stale), 'warn');
    }
}
