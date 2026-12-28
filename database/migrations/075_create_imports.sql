-- 075_create_imports.sql
-- CSV / Excel imports of students and faculty (brief section 10).
--
-- Real school data is messy: merged cells, dates in four formats, duplicate
-- admission numbers, blank rows. The import therefore runs as a DRY RUN first
-- (status = validated) and only commits after the admin reviews the preview.
-- Errors are collected per row rather than aborting the whole file - one bad
-- row out of 800 must not cost the user the other 799.

CREATE TABLE `imports` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `type`             ENUM('students','faculty','guardians','attendance','subjects','timetable') NOT NULL,
    `file_id`          BIGINT UNSIGNED NOT NULL,

    `status`           ENUM('pending','validating','validated','importing','completed','failed','cancelled')
                       NOT NULL DEFAULT 'pending',
    `is_dry_run`       TINYINT(1)      NOT NULL DEFAULT 1,

    `total_rows`       INT UNSIGNED    NOT NULL DEFAULT 0,
    `processed_rows`   INT UNSIGNED    NOT NULL DEFAULT 0,
    `success_rows`     INT UNSIGNED    NOT NULL DEFAULT 0,
    `failed_rows`      INT UNSIGNED    NOT NULL DEFAULT 0,
    `skipped_rows`     INT UNSIGNED    NOT NULL DEFAULT 0,

    `column_mapping`   JSON            NULL COMMENT 'Spreadsheet header -> database field',
    `options`          JSON            NULL COMMENT 'e.g. update_existing, default_academic_year',
    `error_report_id`  BIGINT UNSIGNED NULL COMMENT 'Downloadable per-row error file',
    `error_summary`    JSON            NULL,

    `academic_year_id` INT UNSIGNED    NULL,
    `started_at`       TIMESTAMP       NULL,
    `finished_at`      TIMESTAMP       NULL,
    `imported_by`      BIGINT UNSIGNED NOT NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_imports_uid` (`uid`),
    KEY `idx_imports_tenant` (`tenant_id`, `status`, `created_at`),
    KEY `idx_imports_file`   (`tenant_id`, `file_id`),
    CONSTRAINT `fk_imports_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_imports_file`
        FOREIGN KEY (`tenant_id`, `file_id`) REFERENCES `file_storage` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
