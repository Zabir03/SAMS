-- 048_create_attendance_corrections.sql
-- APPEND-ONLY. The original value is never silently overwritten.
--
-- Attendance is the record a parent may dispute months later ("my child was
-- present on 14 March"). Without this table you cannot answer who changed it,
-- when, or why - and an unexplained change is worse than no system at all.

CREATE TABLE `attendance_corrections` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`            CHAR(26)        NOT NULL,
    `tenant_id`      BIGINT UNSIGNED NOT NULL,
    `record_id`      BIGINT UNSIGNED NOT NULL,
    `session_id`     BIGINT UNSIGNED NOT NULL,
    `student_id`     BIGINT UNSIGNED NOT NULL,

    `old_status`     ENUM('present','absent','leave','half_day','late','holiday') NOT NULL,
    `new_status`     ENUM('present','absent','leave','half_day','late','holiday') NOT NULL,
    `old_minutes_late` SMALLINT UNSIGNED NULL,
    `new_minutes_late` SMALLINT UNSIGNED NULL,

    `reason`         VARCHAR(500)    NOT NULL COMMENT 'Mandatory - a correction without a reason is not accepted',
    `corrected_by`   BIGINT UNSIGNED NOT NULL,
    `approved_by`    BIGINT UNSIGNED NULL COMMENT 'For schools requiring admin approval of faculty corrections',
    `days_after_event` SMALLINT UNSIGNED NULL COMMENT 'How late the correction was; surfaces suspicious patterns',

    `ip_address`     VARBINARY(16)   NULL,
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_corrections_uid` (`uid`),
    KEY `idx_corr_record`  (`tenant_id`, `record_id`, `created_at`),
    KEY `idx_corr_student` (`tenant_id`, `student_id`, `created_at`),
    KEY `idx_corr_actor`   (`tenant_id`, `corrected_by`, `created_at`)
        COMMENT 'Audit view: which teacher corrects most often?',
    CONSTRAINT `fk_corr_record`
        FOREIGN KEY (`tenant_id`, `record_id`) REFERENCES `attendance_records` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_corr_session`
        FOREIGN KEY (`tenant_id`, `session_id`) REFERENCES `attendance_sessions` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_corr_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_corr_actor`
        FOREIGN KEY (`tenant_id`, `corrected_by`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
