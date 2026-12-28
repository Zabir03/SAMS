-- 057_create_assignment_submissions.sql
-- OPTIONAL FEATURE (brief section 20 lists it as Phase 7+). The table ships now
-- so the schema is stable; the UI can arrive later without a migration.

CREATE TABLE `assignment_submissions` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`           CHAR(26)        NOT NULL,
    `tenant_id`     BIGINT UNSIGNED NOT NULL,
    `assignment_id` BIGINT UNSIGNED NOT NULL,
    `student_id`    BIGINT UNSIGNED NOT NULL,
    `file_id`       BIGINT UNSIGNED NULL,

    `content`       TEXT            NULL COMMENT 'Typed answer, when no file is attached',
    `submitted_at`  TIMESTAMP       NULL,
    `is_late`       TINYINT(1)      NOT NULL DEFAULT 0,
    `status`        ENUM('pending','submitted','late','graded','returned') NOT NULL DEFAULT 'pending',

    `marks`         DECIMAL(6,2)    NULL,
    `feedback`      TEXT            NULL,
    `graded_by`     BIGINT UNSIGNED NULL,
    `graded_at`     TIMESTAMP       NULL,

    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_submissions_uid` (`uid`),
    UNIQUE KEY `uq_submission`      (`tenant_id`, `assignment_id`, `student_id`),
    KEY `idx_submission_student` (`tenant_id`, `student_id`, `status`),
    KEY `idx_submission_grading` (`tenant_id`, `assignment_id`, `status`),
    CONSTRAINT `fk_submission_assignment`
        FOREIGN KEY (`tenant_id`, `assignment_id`) REFERENCES `assignments` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_submission_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_submission_file`
        FOREIGN KEY (`tenant_id`, `file_id`) REFERENCES `file_storage` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
