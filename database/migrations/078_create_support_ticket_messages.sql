-- 078_create_support_ticket_messages.sql
-- Threaded replies. is_internal marks a note visible only to platform staff -
-- it must never be rendered in the school-facing view, and that is a rendering
-- rule worth its own test.

CREATE TABLE `support_ticket_messages` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`         CHAR(26)        NOT NULL,
    `ticket_id`   BIGINT UNSIGNED NOT NULL,
    `tenant_id`   BIGINT UNSIGNED NULL,

    `author_id`   BIGINT UNSIGNED NULL,
    `author_name` VARCHAR(150)    NULL COMMENT 'Denormalised for leads and deleted users',
    `author_type` ENUM('customer','staff','system') NOT NULL DEFAULT 'customer',

    `message`     TEXT            NOT NULL,
    `is_internal` TINYINT(1)      NOT NULL DEFAULT 0 COMMENT 'Staff-only note - never shown to the school',
    `attachment_id` BIGINT UNSIGNED NULL,
    `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_messages_uid` (`uid`),
    KEY `idx_ticket_messages` (`ticket_id`, `created_at`),
    CONSTRAINT `fk_ticket_messages_ticket`
        FOREIGN KEY (`ticket_id`) REFERENCES `support_tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
