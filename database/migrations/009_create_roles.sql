-- 009_create_roles.sql
-- tenant_id NULL = system role (shared by every school, not editable by them).
-- tenant_id SET  = a school's own customised role.
-- This is why the unique key includes tenant_id: School A and School B may both
-- have a role called "Co-admin" with different permission sets.

CREATE TABLE `roles` (
    `id`           INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`          CHAR(26)        NOT NULL,
    `tenant_id`    BIGINT UNSIGNED NULL COMMENT 'NULL = system role',
    `name`         VARCHAR(80)     NOT NULL,
    `slug`         VARCHAR(80)     NOT NULL COMMENT 'super_admin, school_admin, co_admin, faculty, student, parent',
    `description`  VARCHAR(255)    NULL,
    `level`        TINYINT UNSIGNED NOT NULL DEFAULT 50
                   COMMENT 'Lower = more powerful. 0=super_admin,10=school_admin,20=co_admin,40=faculty,60=student,70=parent. A user may never assign a role of level lower than their own.',
    `is_system`    TINYINT(1)      NOT NULL DEFAULT 0 COMMENT 'System roles cannot be deleted or renamed',
    `is_editable`  TINYINT(1)      NOT NULL DEFAULT 1 COMMENT 'May a School Admin change its permissions?',
    `created_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`   TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_roles_uid`        (`uid`),
    UNIQUE KEY `uq_roles_tenant_slug` (`tenant_id`, `slug`),
    KEY `idx_roles_tenant` (`tenant_id`, `deleted_at`),
    CONSTRAINT `fk_roles_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
