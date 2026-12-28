-- 031_create_subjects.sql
-- Subjects are school-owned, not global: one school's "Mathematics" is a
-- different row from another's. Seeded with the defaults from the brief
-- (Physics, Chemistry, Biology, Maths, Accountancy, Economics, Business
-- Studies, History, Geography, Political Science, Sociology) per tenant.

CREATE TABLE `subjects` (
    `id`              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`             CHAR(26)        NOT NULL,
    `tenant_id`       BIGINT UNSIGNED NOT NULL,
    `name`            VARCHAR(100)    NOT NULL,
    `code`            VARCHAR(20)     NOT NULL COMMENT 'PHY, CHE, MAT',
    `type`            ENUM('core','elective','practical','language','co_curricular') NOT NULL DEFAULT 'core',
    `has_practical`   TINYINT(1)      NOT NULL DEFAULT 0,
    `track_attendance` TINYINT(1)     NOT NULL DEFAULT 1
                      COMMENT '0 for subjects where only daily attendance is taken',
    `description`     VARCHAR(255)    NULL,
    `display_order`   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active`       TINYINT(1)      NOT NULL DEFAULT 1,
    `created_by`      BIGINT UNSIGNED NULL,
    `created_at`      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`      TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_subjects_uid`         (`uid`),
    UNIQUE KEY `uq_subjects_tenant_code` (`tenant_id`, `code`),
    UNIQUE KEY `uq_subjects_tenant_id`   (`tenant_id`, `id`),
    KEY `idx_subjects_tenant_active` (`tenant_id`, `is_active`, `display_order`),
    CONSTRAINT `fk_subjects_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
