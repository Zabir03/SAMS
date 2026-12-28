-- 011_create_role_permissions.sql
-- Join table. tenant_id is denormalised here purely so the permission cache
-- can be invalidated per tenant without a join back to `roles`.

CREATE TABLE `role_permissions` (
    `id`            INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    `role_id`       INT UNSIGNED      NOT NULL,
    `permission_id` SMALLINT UNSIGNED NOT NULL,
    `tenant_id`     BIGINT UNSIGNED   NULL COMMENT 'Mirrors roles.tenant_id',
    `granted_by`    BIGINT UNSIGNED   NULL,
    `created_at`    TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_role_permission` (`role_id`, `permission_id`),
    KEY `idx_role_perms_tenant` (`tenant_id`),
    KEY `idx_role_perms_permission` (`permission_id`),
    CONSTRAINT `fk_role_perms_role`
        FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_role_perms_permission`
        FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
