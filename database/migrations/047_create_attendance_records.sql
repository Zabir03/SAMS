-- 047_create_attendance_records.sql
--
-- THE LARGEST TABLE IN THE SYSTEM.
-- Rough sizing: 1,200 students x 200 school days x 6 periods = ~1.4M rows per
-- school per year. Index choices here decide whether reports take 200ms or 40s.
--
-- attendance_date and subject_id are DENORMALISED from the session. This is a
-- deliberate exception to normalisation: without them, every "student X in
-- April" query needs a join to sessions before it can filter by date, which
-- kills index usage on the biggest table in the database. They are written once
-- by the same transaction that creates the session and never change.
--
-- STATUSES (brief section 17): Present, Absent, Leave, Half Day, Late, Holiday.
-- Holiday appears here only for override sessions; normally a holiday means no
-- session exists at all.

CREATE TABLE `attendance_records` (
    `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`               CHAR(26)        NOT NULL,
    `tenant_id`         BIGINT UNSIGNED NOT NULL,
    `session_id`        BIGINT UNSIGNED NOT NULL,
    `student_id`        BIGINT UNSIGNED NOT NULL,

    `attendance_date`   DATE            NOT NULL COMMENT 'Denormalised from session - see note',
    `subject_id`        INT UNSIGNED    NULL     COMMENT 'Denormalised from session',
    `subject_key`       INT UNSIGNED    GENERATED ALWAYS AS (IFNULL(`subject_id`, 0)) STORED,

    `status`            ENUM('present','absent','leave','half_day','late','holiday') NOT NULL,
    `minutes_late`      SMALLINT UNSIGNED NULL,
    `half_day_period`   ENUM('first','second') NULL,

    `weight`            DECIMAL(3,2)    NOT NULL DEFAULT 1.00
                        COMMENT 'Credit toward the numerator: present=1.00, half_day=0.50, late=configurable, absent=0.00',
    `counts_in_total`   TINYINT(1)      NOT NULL DEFAULT 1
                        COMMENT '0 excludes the row from the DENOMINATOR (e.g. approved medical leave, if the school configures it so)',

    `leave_request_id`  BIGINT UNSIGNED NULL COMMENT 'Set when this row was produced by an approved leave. FK is RESTRICT, not SET NULL: a composite FK cannot null tenant_id (MySQL 1830), and leave is never hard-deleted anyway',
    `remarks`           VARCHAR(255)    NULL,

    `marked_by`         BIGINT UNSIGNED NOT NULL,
    `marked_at`         TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_corrected`      TINYINT(1)      NOT NULL DEFAULT 0,
    `corrected_by`      BIGINT UNSIGNED NULL,
    `corrected_at`      TIMESTAMP       NULL,

    `created_at`        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_records_uid`       (`uid`),
    UNIQUE KEY `uq_records_tenant_id` (`tenant_id`, `id`),
    -- One row per student per session. The session key already guarantees one
    -- session per class/subject/date/period, so together these make a duplicate
    -- attendance mark structurally impossible.
    UNIQUE KEY `uq_record_session_student` (`tenant_id`, `session_id`, `student_id`),

    KEY `idx_records_student_date` (`tenant_id`, `student_id`, `attendance_date`, `status`)
        COMMENT 'Student attendance history and percentage - the hottest report query',
    KEY `idx_records_subject_student` (`tenant_id`, `subject_key`, `student_id`, `attendance_date`)
        COMMENT 'Subject-wise percentage',
    KEY `idx_records_date_status`  (`tenant_id`, `attendance_date`, `status`)
        COMMENT 'Whole-school daily dashboard',
    KEY `idx_records_session`      (`tenant_id`, `session_id`),
    KEY `idx_records_leave`        (`tenant_id`, `leave_request_id`),

    CONSTRAINT `fk_records_session`
        FOREIGN KEY (`tenant_id`, `session_id`) REFERENCES `attendance_sessions` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_records_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_records_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_records_leave`
        FOREIGN KEY (`tenant_id`, `leave_request_id`) REFERENCES `leave_requests` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_records_marker`
        FOREIGN KEY (`tenant_id`, `marked_by`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
