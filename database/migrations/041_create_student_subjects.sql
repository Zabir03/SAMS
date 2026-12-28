-- 041_create_student_subjects.sql
-- Elective choices. A Science student taking Biology but not Computer Science
-- must not appear on the Computer Science attendance roster, and must not have
-- that subject counted in their attendance denominator.
-- Core subjects do not need rows here - they come from class_subjects.

CREATE TABLE `student_subjects` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,
    `student_id`       BIGINT UNSIGNED NOT NULL,
    `subject_id`       INT UNSIGNED    NOT NULL,
    `is_elective`      TINYINT(1)      NOT NULL DEFAULT 1,
    `opted_on`         DATE            NULL,
    `dropped_on`       DATE            NULL,
    `is_active`        TINYINT(1)      NOT NULL DEFAULT 1,
    `created_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_student_subject` (`tenant_id`, `academic_year_id`, `student_id`, `subject_id`),
    KEY `idx_ss_subject` (`tenant_id`, `academic_year_id`, `subject_id`, `is_active`),
    CONSTRAINT `fk_ss_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ss_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ss_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
