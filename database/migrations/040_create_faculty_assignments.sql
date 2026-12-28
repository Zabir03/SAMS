-- 040_create_faculty_assignments.sql
--
-- ============================================================================
-- THE AUTHORIZATION SPINE OF THE ENTIRE APPLICATION.
-- ============================================================================
-- Every faculty action is checked twice:
--   1. Does the user hold the permission?          (PermissionMiddleware)
--   2. Does a row exist HERE for this class/section/subject/year?  (service)
-- A teacher with attendance.mark still cannot mark a class absent from this
-- table. This is the table that actually prevents IDOR for faculty; the
-- permission alone never does.
--
-- subject_id is NULL for a class_teacher assignment (daily attendance, whole
-- class, no subject), so `subject_key` provides a NULL-safe unique constraint.
-- ============================================================================

CREATE TABLE `faculty_assignments` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,
    `faculty_id`       BIGINT UNSIGNED NOT NULL,
    `class_id`         INT UNSIGNED    NOT NULL,
    `section_id`       INT UNSIGNED    NOT NULL,
    `subject_id`       INT UNSIGNED    NULL COMMENT 'NULL = class-teacher (daily) assignment',

    `subject_key`      INT UNSIGNED    GENERATED ALWAYS AS (IFNULL(`subject_id`, 0)) STORED,

    `role`             ENUM('subject_teacher','class_teacher','assistant','substitute') NOT NULL DEFAULT 'subject_teacher',
    `can_mark_attendance` TINYINT(1)   NOT NULL DEFAULT 1,
    `can_upload_material` TINYINT(1)   NOT NULL DEFAULT 1,
    `can_create_assignment` TINYINT(1) NOT NULL DEFAULT 1,

    `effective_from`   DATE            NULL COMMENT 'Substitutes and mid-year changes',
    `effective_to`     DATE            NULL,
    `is_active`        TINYINT(1)      NOT NULL DEFAULT 1,

    `assigned_by`      BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_fa_uid` (`uid`),
    UNIQUE KEY `uq_fa_unique`
        (`tenant_id`, `academic_year_id`, `faculty_id`, `class_id`, `section_id`, `subject_key`),
    UNIQUE KEY `uq_fa_tenant_id` (`tenant_id`, `id`),
    KEY `idx_fa_lookup`  (`tenant_id`, `faculty_id`, `academic_year_id`, `is_active`)
        COMMENT 'Hit on EVERY faculty request - must stay fast',
    KEY `idx_fa_class`   (`tenant_id`, `academic_year_id`, `class_id`, `section_id`, `subject_key`),
    KEY `idx_fa_subject` (`tenant_id`, `subject_id`),

    CONSTRAINT `fk_fa_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_fa_faculty`
        FOREIGN KEY (`tenant_id`, `faculty_id`) REFERENCES `faculty` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_fa_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_fa_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_fa_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
