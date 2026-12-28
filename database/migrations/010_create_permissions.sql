-- 010_create_permissions.sql
-- PLATFORM SCOPE. Mirrored from config/permissions.php on every deploy.
-- The FILE is the source of truth; this table exists so roles can join against it.

CREATE TABLE `permissions` (
    `id`          SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `slug`        VARCHAR(80)  NOT NULL COMMENT 'resource.action, e.g. attendance.mark',
    `resource`    VARCHAR(40)  NOT NULL COMMENT 'attendance',
    `action`      VARCHAR(40)  NOT NULL COMMENT 'mark',
    `scope`       VARCHAR(20)  NULL     COMMENT 'assigned | own | children | NULL for full',
    `group_name`  VARCHAR(50)  NOT NULL COMMENT 'UI grouping on the role editor screen',
    `label`       VARCHAR(120) NOT NULL,
    `description` VARCHAR(255) NULL,
    `is_platform` TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = Super Admin only, never assignable to a school role',
    `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_permissions_slug` (`slug`),
    KEY `idx_permissions_group` (`group_name`, `resource`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
