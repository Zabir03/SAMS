-- 053_create_timetables.sql
-- One timetable per class+section per academic year, with an effective date
-- range so a mid-year revision does not destroy the old one.
-- Only ONE published timetable may be effective on any given date - enforced in
-- TimetableService, since MySQL has no exclusion constraints.

CREATE TABLE `timetables` (
    `id`               INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,
    `class_id`         INT UNSIGNED    NOT NULL,
    `section_id`       INT UNSIGNED    NOT NULL,
    `stream_id`        INT UNSIGNED    NULL,

    `name`             VARCHAR(120)    NOT NULL COMMENT 'Term 1 Timetable',
    `effective_from`   DATE            NOT NULL,
    `effective_to`     DATE            NULL COMMENT 'NULL = until end of year',
    `status`           ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
    `published_at`     TIMESTAMP       NULL,
    `published_by`     BIGINT UNSIGNED NULL,
    `notes`            VARCHAR(255)    NULL,

    `created_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`       TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_timetables_uid`       (`uid`),
    UNIQUE KEY `uq_timetables_tenant_id` (`tenant_id`, `id`),
    KEY `idx_tt_lookup` (`tenant_id`, `academic_year_id`, `class_id`, `section_id`, `status`),
    KEY `idx_tt_effective` (`tenant_id`, `effective_from`, `effective_to`),
    CONSTRAINT `fk_tt_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_tt_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_tt_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_tt_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_tt_dates` CHECK (`effective_to` IS NULL OR `effective_to` >= `effective_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
