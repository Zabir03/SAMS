-- 037_create_student_enrollments.sql
-- One row per student per academic year. This is the HISTORY table that makes
-- promotion, transfer and "what was this student's attendance in Class 9"
-- answerable. students.class_id is only a cached copy of the current row.

CREATE TABLE `student_enrollments` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `student_id`       BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,
    `class_id`         INT UNSIGNED    NOT NULL,
    `section_id`       INT UNSIGNED    NOT NULL,
    `stream_id`        INT UNSIGNED    NULL,
    `roll_no`          VARCHAR(20)     NULL,

    `enrolled_on`      DATE            NOT NULL,
    `ended_on`         DATE            NULL,
    `result`           ENUM('ongoing','promoted','retained','transferred','left','passed_out')
                       NOT NULL DEFAULT 'ongoing',
    `result_note`      VARCHAR(255)    NULL,
    `attendance_percent` DECIMAL(5,2)  NULL COMMENT 'Frozen at year end for the permanent record',

    `promoted_by`      BIGINT UNSIGNED NULL,
    `promoted_at`      TIMESTAMP       NULL,
    `created_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_enroll_uid`  (`uid`),
    UNIQUE KEY `uq_enroll_year` (`tenant_id`, `student_id`, `academic_year_id`),
    KEY `idx_enroll_student`    (`tenant_id`, `student_id`, `academic_year_id`),
    KEY `idx_enroll_class_year` (`tenant_id`, `academic_year_id`, `class_id`, `section_id`),
    CONSTRAINT `fk_enroll_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_enroll_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_enroll_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_enroll_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_enroll_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
