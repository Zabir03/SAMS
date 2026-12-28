-- 032_create_faculty.sql
-- TENANT SCOPE. 1:1 extension of `users`. Login, name, email and password live
-- on the user row; only employment detail lives here.
-- Created BEFORE `sections` because a section points at its class teacher.

CREATE TABLE `faculty` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `user_id`          BIGINT UNSIGNED NOT NULL,

    `employee_code`    VARCHAR(30)     NOT NULL COMMENT 'Unique Faculty ID per brief section 11',
    `designation`      VARCHAR(80)     NULL COMMENT 'PGT / TGT / Lecturer',
    `department`       VARCHAR(80)     NULL,
    `qualification`    VARCHAR(191)    NULL,
    `specialization`   VARCHAR(191)    NULL,
    `experience_years` DECIMAL(4,1)    NULL,

    `employment_type`  ENUM('permanent','contract','probation','part_time','visiting') NOT NULL DEFAULT 'permanent',
    `joining_date`     DATE            NULL,
    `relieving_date`   DATE            NULL,
    `status`           ENUM('active','on_leave','suspended','resigned','retired') NOT NULL DEFAULT 'active',

    `can_mark_attendance` TINYINT(1)   NOT NULL DEFAULT 1,
    `can_correct_attendance` TINYINT(1) NOT NULL DEFAULT 0
                       COMMENT 'Fine-grained switch on top of the attendance.correct permission',
    `correction_window_hours` SMALLINT UNSIGNED NULL
                       COMMENT 'NULL = use the school default from tenant_settings',

    `emergency_contact` VARCHAR(20)    NULL,
    `blood_group`      VARCHAR(5)      NULL,
    `address`          TEXT            NULL,

    `created_by`       BIGINT UNSIGNED NULL,
    `updated_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`       TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_faculty_uid`         (`uid`),
    UNIQUE KEY `uq_faculty_tenant_code` (`tenant_id`, `employee_code`),
    UNIQUE KEY `uq_faculty_user`        (`user_id`),
    UNIQUE KEY `uq_faculty_tenant_id`   (`tenant_id`, `id`),
    KEY `idx_faculty_tenant_status` (`tenant_id`, `status`, `deleted_at`),
    CONSTRAINT `fk_faculty_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_faculty_user`
        FOREIGN KEY (`tenant_id`, `user_id`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
