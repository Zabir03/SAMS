-- 026_create_academic_years.sql
-- TENANT SCOPE. Every academic record is anchored to a year, which is what
-- makes promotion, historical attendance and year-on-year reports possible.
-- is_current is enforced single-per-tenant by AcademicYearService (MySQL has
-- no partial unique index).

CREATE TABLE `academic_years` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`         CHAR(26)        NOT NULL,
    `tenant_id`   BIGINT UNSIGNED NOT NULL,
    `name`        VARCHAR(20)     NOT NULL COMMENT '2026-27',
    `start_date`  DATE            NOT NULL,
    `end_date`    DATE            NOT NULL,
    `is_current`  TINYINT(1)      NOT NULL DEFAULT 0,
    `is_locked`   TINYINT(1)      NOT NULL DEFAULT 0
                  COMMENT 'Locked years reject all writes: attendance, enrolment, marks',
    `locked_at`   TIMESTAMP       NULL,
    `locked_by`   BIGINT UNSIGNED NULL,
    `created_by`  BIGINT UNSIGNED NULL,
    `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`  TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_years_uid`         (`uid`),
    UNIQUE KEY `uq_years_tenant_name` (`tenant_id`, `name`),
    UNIQUE KEY `uq_years_tenant_id`   (`tenant_id`, `id`),
    KEY `idx_years_tenant_current` (`tenant_id`, `is_current`, `deleted_at`),
    CONSTRAINT `fk_years_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_years_dates` CHECK (`end_date` > `start_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
