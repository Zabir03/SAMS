-- 034_create_students.sql
-- TENANT SCOPE. 1:1 extension of `users`. The CURRENT class/section/stream live
-- here for fast lookups; the full history lives in student_enrollments.
-- Soft delete only - attendance history must never be orphaned.

CREATE TABLE `students` (
    `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`               CHAR(26)        NOT NULL,
    `tenant_id`         BIGINT UNSIGNED NOT NULL,
    `user_id`           BIGINT UNSIGNED NOT NULL,

    `admission_no`      VARCHAR(30)     NOT NULL,
    `roll_no`           VARCHAR(20)     NULL COMMENT 'Unique within class+section+year',
    `academic_year_id`  INT UNSIGNED    NOT NULL COMMENT 'Current year',
    `class_id`          INT UNSIGNED    NOT NULL,
    `section_id`        INT UNSIGNED    NOT NULL,
    `stream_id`         INT UNSIGNED    NULL COMMENT 'Only for classes 11-12',

    `admission_date`    DATE            NULL,
    `date_of_birth`     DATE            NULL,
    `gender`            ENUM('male','female','other','undisclosed') NULL,
    `blood_group`       VARCHAR(5)      NULL,
    `nationality`       VARCHAR(50)     NULL,
    `religion`          VARCHAR(50)     NULL,
    `category`          VARCHAR(30)     NULL COMMENT 'General / OBC / SC / ST - required by Indian boards',
    `mother_tongue`     VARCHAR(50)     NULL,

    `address_line1`     VARCHAR(191)    NULL,
    `address_line2`     VARCHAR(191)    NULL,
    `city`              VARCHAR(100)    NULL,
    `state`             VARCHAR(100)    NULL,
    `postal_code`       VARCHAR(20)     NULL,
    `emergency_contact` VARCHAR(20)     NULL,
    `medical_notes`     TEXT            NULL COMMENT 'Allergies etc. Sensitive - restricted by permission',

    `previous_school`   VARCHAR(191)    NULL,
    `transport_mode`    ENUM('own','school_bus','public','walk') NULL,
    `hostel_resident`   TINYINT(1)      NOT NULL DEFAULT 0,

    `status`            ENUM('active','inactive','alumni','transferred','left','suspended') NOT NULL DEFAULT 'active',
    `status_changed_at` TIMESTAMP       NULL,
    `left_date`         DATE            NULL,
    `left_reason`       VARCHAR(255)    NULL,

    `created_by`        BIGINT UNSIGNED NULL,
    `updated_by`        BIGINT UNSIGNED NULL,
    `deleted_by`        BIGINT UNSIGNED NULL,
    `created_at`        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`        TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_students_uid`            (`uid`),
    UNIQUE KEY `uq_students_tenant_admission` (`tenant_id`, `admission_no`),
    UNIQUE KEY `uq_students_user`           (`user_id`),
    UNIQUE KEY `uq_students_tenant_id`      (`tenant_id`, `id`),
    UNIQUE KEY `uq_students_roll`           (`tenant_id`, `academic_year_id`, `class_id`, `section_id`, `roll_no`),
    KEY `idx_students_tenant_class_section` (`tenant_id`, `class_id`, `section_id`, `status`),
    KEY `idx_students_tenant_year`          (`tenant_id`, `academic_year_id`, `status`),
    KEY `idx_students_tenant_status`        (`tenant_id`, `status`, `deleted_at`),
    KEY `idx_students_stream`               (`tenant_id`, `stream_id`),

    CONSTRAINT `fk_students_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_students_user`
        FOREIGN KEY (`tenant_id`, `user_id`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_students_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_students_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_students_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_students_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
