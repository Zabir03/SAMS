-- 036_create_parent_students.sql
-- THE PARENT AUTHORIZATION TABLE. Every parent-facing query joins through here.
-- If a row does not exist, the parent cannot see that child - no permission
-- setting can override it, because this is a record-level check in the service
-- layer, not a coarse permission.

CREATE TABLE `parent_students` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `guardian_id`      BIGINT UNSIGNED NOT NULL,
    `student_id`       BIGINT UNSIGNED NOT NULL,

    `relation`         ENUM('father','mother','guardian','grandparent','sibling','other') NOT NULL,
    `is_primary`       TINYINT(1)      NOT NULL DEFAULT 0 COMMENT 'Primary contact for alerts',
    `can_apply_leave`  TINYINT(1)      NOT NULL DEFAULT 1,
    `can_view_reports` TINYINT(1)      NOT NULL DEFAULT 1,
    `receives_alerts`  TINYINT(1)      NOT NULL DEFAULT 1,
    `is_emergency_contact` TINYINT(1)  NOT NULL DEFAULT 0,

    `created_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_parent_student` (`tenant_id`, `guardian_id`, `student_id`),
    KEY `idx_ps_student`  (`tenant_id`, `student_id`),
    KEY `idx_ps_guardian` (`tenant_id`, `guardian_id`),
    CONSTRAINT `fk_ps_guardian`
        FOREIGN KEY (`tenant_id`, `guardian_id`) REFERENCES `guardians` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ps_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
