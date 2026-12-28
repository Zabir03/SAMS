-- 033_create_sections.sql
-- TENANT SCOPE. Section A/B/C within a class. class_teacher_id is nullable
-- because a section may exist before a teacher is assigned, and the FK is
-- ON DELETE RESTRICT on both refs: a COMPOSITE fk cannot use SET NULL, because
-- MySQL would have to null tenant_id too (error 1830). Faculty and rooms are
-- soft-deleted anyway, so RESTRICT is the correct semantic regardless.

CREATE TABLE `sections` (
    `id`               INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `class_id`         INT UNSIGNED    NOT NULL,
    `stream_id`        INT UNSIGNED    NULL COMMENT 'Set for stream-specific sections, e.g. 11-A Science',

    `stream_key`       INT UNSIGNED    GENERATED ALWAYS AS (IFNULL(`stream_id`, 0)) STORED
                       COMMENT 'NULL-safe stream for the unique key; NULL stream_id would otherwise permit duplicate section names',

    `name`             VARCHAR(30)     NOT NULL COMMENT 'A',
    `capacity`         SMALLINT UNSIGNED NULL,
    `class_teacher_id` BIGINT UNSIGNED NULL,
    `room_id`          INT UNSIGNED    NULL COMMENT 'Home room',
    `display_order`    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1)      NOT NULL DEFAULT 1,

    `created_by`       BIGINT UNSIGNED NULL,
    `updated_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`       TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sections_uid`   (`uid`),
    UNIQUE KEY `uq_sections_name`  (`tenant_id`, `class_id`, `stream_key`, `name`),
    UNIQUE KEY `uq_sections_tenant_id` (`tenant_id`, `id`),
    KEY `idx_sections_tenant_class` (`tenant_id`, `class_id`, `is_active`),
    KEY `idx_sections_teacher`      (`tenant_id`, `class_teacher_id`),
    CONSTRAINT `fk_sections_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sections_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sections_teacher`
        FOREIGN KEY (`tenant_id`, `class_teacher_id`) REFERENCES `faculty` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sections_room`
        FOREIGN KEY (`tenant_id`, `room_id`) REFERENCES `rooms` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
