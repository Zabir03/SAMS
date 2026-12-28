-- 046_create_attendance_sessions.sql
--
-- ============================================================================
-- ONE ROW PER MARKING EVENT, NOT PER STUDENT.
-- ============================================================================
-- A session is "Class 10-A, Physics, period 3, 21 August 2026". The 45 student
-- rows hang off it in attendance_records.
--
-- WHY THE SPLIT MATTERS:
--   1. DUPLICATE PREVENTION BECOMES A DATABASE GUARANTEE. Two teachers hitting
--      Submit at the same instant produce ONE session; the second insert fails
--      on uq_session_unique with error 1062 and is handled, not duplicated.
--      A flat "one row per student per day" table can only prevent this with
--      application-level checking, which races.
--   2. ATOMICITY. Marking a class = 1 session insert + 1 bulk record insert
--      inside one transaction. Either the whole class is marked or none of it.
--   3. METADATA LIVES ONCE. Who marked it, when, whether it is finalised or
--      locked - stored once, not repeated 45 times.
--
-- THE GENERATED COLUMNS:
--   subject_id is NULL for daily attendance; period_no is NULL when a school
--   does not use periods. MySQL treats every NULL as distinct, so a UNIQUE key
--   containing them would permit unlimited duplicates - exactly the bug we are
--   trying to make impossible. IFNULL(x, 0) turns "not applicable" into a real,
--   comparable value.

CREATE TABLE `attendance_sessions` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,

    `class_id`         INT UNSIGNED    NOT NULL,
    `section_id`       INT UNSIGNED    NOT NULL,
    `stream_id`        INT UNSIGNED    NULL,
    `subject_id`       INT UNSIGNED    NULL COMMENT 'NULL for daily attendance',

    `type`             ENUM('daily','subject') NOT NULL DEFAULT 'daily',
    `attendance_date`  DATE            NOT NULL,
    `period_no`        TINYINT UNSIGNED NULL,

    `subject_key`      INT UNSIGNED     GENERATED ALWAYS AS (IFNULL(`subject_id`, 0)) STORED,
    `period_key`       TINYINT UNSIGNED GENERATED ALWAYS AS (IFNULL(`period_no`, 0))  STORED,

    `total_students`   SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Roster size AT MARKING TIME',
    `present_count`    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `absent_count`     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `leave_count`      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `late_count`       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `half_day_count`   SMALLINT UNSIGNED NOT NULL DEFAULT 0,

    `status`           ENUM('draft','final','corrected','void') NOT NULL DEFAULT 'draft',
    `marked_by`        BIGINT UNSIGNED NOT NULL COMMENT 'users.id',
    `marked_at`        TIMESTAMP       NULL,
    `finalized_at`     TIMESTAMP       NULL,
    `locked_at`        TIMESTAMP       NULL COMMENT 'After this, only a correction with permission can change records',

    `is_holiday_override` TINYINT(1)   NOT NULL DEFAULT 0
                       COMMENT 'Set when an admin deliberately marks on a holiday',
    `override_reason`  VARCHAR(255)    NULL,
    `remarks`          VARCHAR(500)    NULL,

    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sessions_uid`       (`uid`),
    UNIQUE KEY `uq_sessions_tenant_id` (`tenant_id`, `id`),
    -- The constraint that makes duplicate attendance impossible:
    UNIQUE KEY `uq_session_unique`
        (`tenant_id`, `class_id`, `section_id`, `subject_key`, `attendance_date`, `period_key`),

    KEY `idx_sessions_tenant_date`   (`tenant_id`, `attendance_date`, `status`),
    KEY `idx_sessions_class_date`    (`tenant_id`, `class_id`, `section_id`, `attendance_date`),
    KEY `idx_sessions_marker`        (`tenant_id`, `marked_by`, `attendance_date`),
    KEY `idx_sessions_year_pending`  (`tenant_id`, `academic_year_id`, `status`, `attendance_date`),

    CONSTRAINT `fk_sessions_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sessions_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sessions_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sessions_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sessions_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sessions_marker`
        FOREIGN KEY (`tenant_id`, `marked_by`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
