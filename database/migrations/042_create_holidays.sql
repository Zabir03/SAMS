-- 042_create_holidays.sql
-- TENANT SCOPE. Holidays are consulted BEFORE any attendance session is opened.
-- A date covered by a holiday cannot be marked unless an authorised admin
-- explicitly overrides it (brief section 23).
--
-- applies_to lets a school declare a holiday for one class only (e.g. Class 12
-- board-exam study leave) without closing the whole school.

CREATE TABLE `holidays` (
    `id`               INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,

    `name`             VARCHAR(120)    NOT NULL,
    `description`      VARCHAR(255)    NULL,
    `type`             ENUM('national','festival','school','vacation','weekend_override','custom')
                       NOT NULL DEFAULT 'school',

    `start_date`       DATE            NOT NULL,
    `end_date`         DATE            NOT NULL COMMENT 'Same as start_date for a single day',

    `applies_to`       ENUM('all','class','section','stream') NOT NULL DEFAULT 'all',
    `class_id`         INT UNSIGNED    NULL,
    `section_id`       INT UNSIGNED    NULL,
    `stream_id`        INT UNSIGNED    NULL,

    `is_working_day`   TINYINT(1)      NOT NULL DEFAULT 0
                       COMMENT '1 = this row RECLAIMS a normally-off day as working (e.g. a Saturday makeup class)',
    `counts_in_denominator` TINYINT(1) NOT NULL DEFAULT 0
                       COMMENT 'Almost always 0: a holiday must not depress attendance percentages',

    `created_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`       TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_holidays_uid` (`uid`),
    KEY `idx_holidays_tenant_range` (`tenant_id`, `start_date`, `end_date`, `deleted_at`)
        COMMENT 'The hot lookup: is DATE X a holiday for this school?',
    KEY `idx_holidays_year`  (`tenant_id`, `academic_year_id`),
    KEY `idx_holidays_class` (`tenant_id`, `class_id`, `section_id`),
    CONSTRAINT `fk_holidays_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_holidays_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_holidays_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_holidays_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `chk_holidays_dates` CHECK (`end_date` >= `start_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
