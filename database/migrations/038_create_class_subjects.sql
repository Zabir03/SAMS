-- 038_create_class_subjects.sql
-- Which subjects a class (and stream) studies in a given year.
-- stream_id is nullable for classes 8-10, which have no streams. Because MySQL
-- treats NULLs as distinct in a UNIQUE key, a generated `stream_key` column is
-- used in the unique constraint so that (class, subject, NULL stream) cannot be
-- inserted twice. The same trick is used throughout the attendance module.

-- MYSQL RESTRICTION (found by running this against MySQL 8.0.46, not by reading
-- the manual): a foreign key on a column that is a BASE COLUMN of a STORED
-- generated column may not use ON DELETE CASCADE or SET NULL. MySQL rejects the
-- whole CREATE TABLE with a bare "1215 Cannot add foreign key constraint" and
-- names neither the column nor the reason.
-- Both affected FKs are therefore RESTRICT, which is the right semantic anyway:
-- streams and subjects are soft-deleted, never hard-deleted.

CREATE TABLE `class_subjects` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,
    `class_id`         INT UNSIGNED    NOT NULL,
    `stream_id`        INT UNSIGNED    NULL,
    `subject_id`       INT UNSIGNED    NOT NULL,

    `stream_key`       INT UNSIGNED    GENERATED ALWAYS AS (IFNULL(`stream_id`, 0)) STORED
                       COMMENT 'NULL-safe stream for the unique key',

    `is_mandatory`     TINYINT(1)      NOT NULL DEFAULT 1,
    `weekly_periods`   TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Used to validate the timetable',
    `max_marks`        SMALLINT UNSIGNED NULL,
    `pass_marks`       SMALLINT UNSIGNED NULL,
    `track_attendance` TINYINT(1)      NOT NULL DEFAULT 1
                       COMMENT '0 for subjects like Library that are timetabled but not attendance-tracked',
    `display_order`    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1)      NOT NULL DEFAULT 1,

    `created_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_class_subject` (`tenant_id`, `academic_year_id`, `class_id`, `stream_key`, `subject_id`),
    KEY `idx_cs_lookup`  (`tenant_id`, `academic_year_id`, `class_id`, `is_active`),
    KEY `idx_cs_subject` (`tenant_id`, `subject_id`),
    CONSTRAINT `fk_cs_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cs_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cs_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_cs_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
