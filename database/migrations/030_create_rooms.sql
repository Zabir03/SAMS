-- 030_create_rooms.sql
-- Physical rooms. Needed so the timetable can detect "two classes booked into
-- the physics lab at period 3".

CREATE TABLE `rooms` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`         CHAR(26)        NOT NULL,
    `tenant_id`   BIGINT UNSIGNED NOT NULL,
    `name`        VARCHAR(80)     NOT NULL,
    `code`        VARCHAR(20)     NULL,
    `type`        ENUM('classroom','lab','library','hall','activity','other') NOT NULL DEFAULT 'classroom',
    `building`    VARCHAR(80)     NULL,
    `floor`       VARCHAR(20)     NULL,
    `capacity`    SMALLINT UNSIGNED NULL,
    `is_active`   TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`  TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rooms_uid`         (`uid`),
    UNIQUE KEY `uq_rooms_tenant_name` (`tenant_id`, `name`),
    UNIQUE KEY `uq_rooms_tenant_id`   (`tenant_id`, `id`),
    KEY `idx_rooms_tenant_active` (`tenant_id`, `is_active`),
    CONSTRAINT `fk_rooms_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
