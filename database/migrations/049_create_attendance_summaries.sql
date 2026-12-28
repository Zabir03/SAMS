-- 049_create_attendance_summaries.sql
--
-- A REBUILDABLE CACHE, NOT A SOURCE OF TRUTH.
-- Built nightly by `attendance:build-summaries` from attendance_records.
--
-- THE RULE (brief section 18: avoid redundant calculated values):
--   Dashboards and list screens read THIS table.
--   Reports, certificates, and anything a parent sees are computed LIVE from
--   attendance_records.
-- If this table is ever wrong, TRUNCATE and rebuild - nothing depends on it
-- that cannot be recomputed.
--
-- period_month is stored as an INT (202608) rather than a DATE so the unique
-- key stays narrow and range scans by month are trivial.

-- MYSQL RESTRICTION (found by running this against MySQL 8.0.46, not by reading
-- the manual): a foreign key on a column that is a BASE COLUMN of a STORED
-- generated column may not use ON DELETE CASCADE or SET NULL. MySQL rejects the
-- whole CREATE TABLE with a bare "1215 Cannot add foreign key constraint" and
-- names neither the column nor the reason.
-- Both affected FKs are therefore RESTRICT, which is the right semantic anyway:
-- streams and subjects are soft-deleted, never hard-deleted.

CREATE TABLE `attendance_summaries` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `student_id`       BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,
    `subject_id`       INT UNSIGNED    NULL COMMENT 'NULL = overall daily attendance',
    `subject_key`      INT UNSIGNED    GENERATED ALWAYS AS (IFNULL(`subject_id`, 0)) STORED,
    `period_month`     MEDIUMINT UNSIGNED NOT NULL COMMENT 'YYYYMM, e.g. 202608',

    `working_days`     SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'The DENOMINATOR',
    `present_count`    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `absent_count`     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `leave_count`      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `half_day_count`   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `late_count`       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `weighted_present` DECIMAL(6,2)    NOT NULL DEFAULT 0.00 COMMENT 'Sum of records.weight - the NUMERATOR',
    `percentage`       DECIMAL(5,2)    NOT NULL DEFAULT 0.00,

    `computed_at`      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `source_row_count` INT UNSIGNED    NOT NULL DEFAULT 0 COMMENT 'Rows aggregated; drift detection',

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_summary`
        (`tenant_id`, `student_id`, `academic_year_id`, `subject_key`, `period_month`),
    KEY `idx_summary_year`      (`tenant_id`, `academic_year_id`, `period_month`),
    KEY `idx_summary_defaulter` (`tenant_id`, `academic_year_id`, `percentage`)
        COMMENT 'Students below the attendance threshold',
    CONSTRAINT `fk_summary_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_summary_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_summary_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
