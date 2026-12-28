-- 039_create_faculty_subjects.sql
-- What a teacher is QUALIFIED to teach. This is a capability list used to
-- populate dropdowns and validate assignments. It grants NO access by itself -
-- access comes only from faculty_assignments.

CREATE TABLE `faculty_subjects` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`      BIGINT UNSIGNED NOT NULL,
    `faculty_id`     BIGINT UNSIGNED NOT NULL,
    `subject_id`     INT UNSIGNED    NOT NULL,
    `proficiency`    ENUM('primary','secondary','support') NOT NULL DEFAULT 'primary',
    `max_level`      TINYINT UNSIGNED NULL COMMENT 'Highest class level they may teach this subject at',
    `created_by`     BIGINT UNSIGNED NULL,
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_faculty_subject` (`tenant_id`, `faculty_id`, `subject_id`),
    KEY `idx_fs_subject` (`tenant_id`, `subject_id`),
    CONSTRAINT `fk_fs_faculty`
        FOREIGN KEY (`tenant_id`, `faculty_id`) REFERENCES `faculty` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_fs_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
