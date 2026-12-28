-- 050_create_timetable_periods.sql
-- The bell schedule. Shared by the timetable (Group 4) and by subject-wise
-- attendance, which records period_no.
-- Breaks are rows too (is_break = 1) so the printed timetable renders correctly.

CREATE TABLE `timetable_periods` (
    `id`               INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,

    `period_no`        TINYINT UNSIGNED NOT NULL,
    `name`             VARCHAR(50)     NOT NULL COMMENT 'Period 1, Lunch Break, Assembly',
    `start_time`       TIME            NOT NULL,
    `end_time`         TIME            NOT NULL,
    `is_break`         TINYINT(1)      NOT NULL DEFAULT 0,
    `applies_to_class_id` INT UNSIGNED NULL COMMENT 'NULL = all classes; set when senior classes run a different schedule',
    `display_order`    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1)      NOT NULL DEFAULT 1,

    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_periods_uid`       (`uid`),
    UNIQUE KEY `uq_periods_tenant_id` (`tenant_id`, `id`),
    UNIQUE KEY `uq_period_no` (`tenant_id`, `academic_year_id`, `period_no`, `applies_to_class_id`),
    KEY `idx_periods_lookup` (`tenant_id`, `academic_year_id`, `is_active`, `display_order`),
    CONSTRAINT `fk_periods_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_periods_class`
        FOREIGN KEY (`tenant_id`, `applies_to_class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `chk_period_times` CHECK (`end_time` > `start_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
