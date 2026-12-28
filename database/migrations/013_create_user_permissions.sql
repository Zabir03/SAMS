-- 013_create_user_permissions.sql
-- Per-user overrides on top of the role. effect='revoke' beats effect='grant'.
-- Effective set = role permissions + grants - revokes.

CREATE TABLE `user_permissions` (
    `id`            BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    `tenant_id`     BIGINT UNSIGNED   NULL,
    `user_id`       BIGINT UNSIGNED   NOT NULL,
    `permission_id` SMALLINT UNSIGNED NOT NULL,
    `effect`        ENUM('grant','revoke') NOT NULL,
    `reason`        VARCHAR(255)      NULL,
    `granted_by`    BIGINT UNSIGNED   NULL,
    `expires_at`    TIMESTAMP         NULL COMMENT 'Temporary elevation, e.g. exam-week attendance correction',
    `created_at`    TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_permission` (`user_id`, `permission_id`),
    KEY `idx_user_perms_tenant` (`tenant_id`, `user_id`),
    CONSTRAINT `fk_user_perms_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_perms_permission`
        FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
