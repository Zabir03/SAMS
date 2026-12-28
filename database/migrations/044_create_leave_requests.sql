-- 044_create_leave_requests.sql
-- TENANT SCOPE. Covers student leave, faculty leave, and leave submitted by a
-- parent on behalf of a child (brief section 22).
--
-- POLYMORPHIC BY DESIGN: applicant_type + applicant_id points at either
-- `students` or `faculty`. MySQL cannot express a conditional foreign key, so
-- this ONE relationship is enforced in LeaveService rather than by InnoDB.
-- Documented deliberately - it is the only unguarded reference in the schema,
-- and it stays inside a tenant because tenant_id is still on the row and every
-- query is scoped.
--
-- Created BEFORE attendance_records, which links to it.

CREATE TABLE `leave_requests` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,

    `applicant_type`   ENUM('student','faculty') NOT NULL,
    `applicant_id`     BIGINT UNSIGNED NOT NULL COMMENT 'students.id or faculty.id - see note above',
    `submitted_by`     BIGINT UNSIGNED NOT NULL COMMENT 'users.id - may be a parent applying for a child',
    `on_behalf`        TINYINT(1)      NOT NULL DEFAULT 0,

    `leave_type`       ENUM('sick','casual','emergency','planned','medical','maternity','bereavement','other')
                       NOT NULL DEFAULT 'casual',
    `from_date`        DATE            NOT NULL,
    `to_date`          DATE            NOT NULL,
    `is_half_day`      TINYINT(1)      NOT NULL DEFAULT 0,
    `half_day_period`  ENUM('first','second') NULL,
    `total_days`       DECIMAL(4,1)    NOT NULL COMMENT 'Excludes holidays and non-working days',

    `reason`           TEXT            NOT NULL,
    `attachment_path`  VARCHAR(255)    NULL COMMENT 'Replaced by a file_storage FK in Group 4',

    `status`           ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    `decided_by`       BIGINT UNSIGNED NULL,
    `decided_at`       TIMESTAMP       NULL,
    `decision_note`    VARCHAR(500)    NULL,
    `cancelled_at`     TIMESTAMP       NULL,

    `affects_attendance` TINYINT(1)    NOT NULL DEFAULT 1
                       COMMENT '1 = approving this writes Leave into attendance_records for the range',

    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_leave_uid`       (`uid`),
    UNIQUE KEY `uq_leave_tenant_id` (`tenant_id`, `id`),
    KEY `idx_leave_applicant` (`tenant_id`, `applicant_type`, `applicant_id`, `from_date`),
    KEY `idx_leave_pending`   (`tenant_id`, `status`, `from_date`) COMMENT 'Approver inbox',
    KEY `idx_leave_range`     (`tenant_id`, `from_date`, `to_date`),
    CONSTRAINT `fk_leave_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_leave_submitter`
        FOREIGN KEY (`tenant_id`, `submitted_by`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_leave_dates` CHECK (`to_date` >= `from_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
