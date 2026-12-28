-- 043_create_working_day_rules.sql
-- TENANT SCOPE. The weekly pattern: which weekdays a school actually operates.
-- One row per weekday per academic year.
--
-- WHY THIS TABLE EXISTS AT ALL:
-- Attendance percentage = present / working_days. Get the DENOMINATOR wrong and
-- every number a parent sees is wrong. A school running six days with alternate
-- Saturdays off cannot be represented by "weekends are Sat+Sun", so the pattern
-- is data, not a hard-coded assumption.
--
-- weekday uses ISO numbering: 1 = Monday ... 7 = Sunday.

CREATE TABLE `working_day_rules` (
    `id`               INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,
    `weekday`          TINYINT UNSIGNED NOT NULL COMMENT '1=Mon .. 7=Sun (ISO-8601)',

    `is_working`       TINYINT(1)      NOT NULL DEFAULT 1,
    `week_pattern`     ENUM('every','odd','even','1st','2nd','3rd','4th','last') NOT NULL DEFAULT 'every'
                       COMMENT 'Handles "2nd and 4th Saturday off" without a row per date',
    `day_type`         ENUM('full','half') NOT NULL DEFAULT 'full',
    `periods_count`    TINYINT UNSIGNED NULL COMMENT 'Expected teaching periods; used to flag unmarked sessions',

    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_working_day` (`tenant_id`, `academic_year_id`, `weekday`, `week_pattern`),
    KEY `idx_working_lookup` (`tenant_id`, `academic_year_id`, `is_working`),
    CONSTRAINT `fk_working_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `chk_weekday_range` CHECK (`weekday` BETWEEN 1 AND 7)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
