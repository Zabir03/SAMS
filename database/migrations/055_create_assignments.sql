-- 055_create_assignments.sql
-- Faculty create; students and parents read (brief section 20).
-- section_id NULL = the assignment applies to every section of the class.

CREATE TABLE `assignments` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,

    `class_id`         INT UNSIGNED    NOT NULL,
    `section_id`       INT UNSIGNED    NULL COMMENT 'NULL = all sections of the class',
    `stream_id`        INT UNSIGNED    NULL,
    `subject_id`       INT UNSIGNED    NOT NULL,
    `faculty_id`       BIGINT UNSIGNED NOT NULL,

    `title`            VARCHAR(200)    NOT NULL,
    `description`      TEXT            NULL,
    `instructions`     TEXT            NULL,
    `assigned_date`    DATE            NOT NULL,
    `due_date`         DATETIME        NOT NULL,
    `max_marks`        SMALLINT UNSIGNED NULL,
    `allow_submission` TINYINT(1)      NOT NULL DEFAULT 0 COMMENT 'Online submission is optional per assignment',
    `allow_late`       TINYINT(1)      NOT NULL DEFAULT 1,

    `status`           ENUM('draft','published','closed','archived') NOT NULL DEFAULT 'draft',
    `published_at`     TIMESTAMP       NULL,
    `notified_at`      TIMESTAMP       NULL COMMENT 'Guard against re-notifying on every edit',

    `created_by`       BIGINT UNSIGNED NOT NULL,
    `updated_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`       TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_assignments_uid`       (`uid`),
    UNIQUE KEY `uq_assignments_tenant_id` (`tenant_id`, `id`),
    KEY `idx_assign_target` (`tenant_id`, `class_id`, `section_id`, `subject_id`, `due_date`),
    KEY `idx_assign_due`    (`tenant_id`, `status`, `due_date`) COMMENT 'Due-tomorrow reminder cron',
    KEY `idx_assign_faculty`(`tenant_id`, `faculty_id`, `created_at`),
    CONSTRAINT `fk_assign_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_assign_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_assign_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_assign_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_assign_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_assign_faculty`
        FOREIGN KEY (`tenant_id`, `faculty_id`) REFERENCES `faculty` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
