-- 054_create_timetable_slots.sql
-- One row per weekday per period per timetable.
--
-- CONFLICT DETECTION (brief section 21) is what these indexes are for:
--   * idx_slot_faculty_conflict - is this teacher already booked at this
--     weekday+period anywhere in the school?
--   * idx_slot_room_conflict    - is this room already booked?
-- Both checks run BEFORE insert in ConflictDetector. They cannot be unique
-- constraints because a conflict spans MULTIPLE timetables (different sections),
-- and the academic_year_id needed to scope them is denormalised here for exactly
-- that reason.

CREATE TABLE `timetable_slots` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `timetable_id`     INT UNSIGNED    NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL COMMENT 'Denormalised - needed to scope conflict lookups',

    `weekday`          TINYINT UNSIGNED NOT NULL COMMENT '1=Mon .. 7=Sun (ISO-8601)',
    `period_id`        INT UNSIGNED    NOT NULL,
    `subject_id`       INT UNSIGNED    NULL COMMENT 'NULL for free periods and breaks',
    `faculty_id`       BIGINT UNSIGNED NULL,
    `room_id`          INT UNSIGNED    NULL,
    `slot_type`        ENUM('class','lab','break','free','activity','assembly') NOT NULL DEFAULT 'class',
    `notes`            VARCHAR(191)    NULL,

    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_slots_uid` (`uid`),
    UNIQUE KEY `uq_slot_unique` (`tenant_id`, `timetable_id`, `weekday`, `period_id`)
        COMMENT 'A section cannot have two subjects in one period',
    KEY `idx_slot_faculty_conflict` (`tenant_id`, `academic_year_id`, `faculty_id`, `weekday`, `period_id`),
    KEY `idx_slot_room_conflict`    (`tenant_id`, `academic_year_id`, `room_id`, `weekday`, `period_id`),
    KEY `idx_slot_timetable`        (`tenant_id`, `timetable_id`, `weekday`),
    CONSTRAINT `fk_slots_timetable`
        FOREIGN KEY (`tenant_id`, `timetable_id`) REFERENCES `timetables` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_slots_period`
        FOREIGN KEY (`tenant_id`, `period_id`) REFERENCES `timetable_periods` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_slots_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_slots_faculty`
        FOREIGN KEY (`tenant_id`, `faculty_id`) REFERENCES `faculty` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_slots_room`
        FOREIGN KEY (`tenant_id`, `room_id`) REFERENCES `rooms` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_slot_weekday` CHECK (`weekday` BETWEEN 1 AND 7)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
