-- 063_create_notifications.sql
-- In-app notifications. This is the ONLY channel written synchronously during a
-- request; mail and SMS go to a queue, so a dead SMTP server can never stop a
-- teacher from marking attendance.

CREATE TABLE `notifications` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`         CHAR(26)        NOT NULL,
    `tenant_id`   BIGINT UNSIGNED NULL COMMENT 'NULL for platform notifications to Super Admin',
    `user_id`     BIGINT UNSIGNED NOT NULL,

    `type`        VARCHAR(80)     NOT NULL COMMENT 'Matches notification_templates.key_name',
    `title`       VARCHAR(200)    NOT NULL,
    `body`        VARCHAR(1000)   NULL,
    `icon`        VARCHAR(40)     NULL,
    `priority`    ENUM('low','normal','high') NOT NULL DEFAULT 'normal',
    `action_url`  VARCHAR(255)    NULL,
    `data`        JSON            NULL COMMENT 'Entity ids for deep linking - no PII beyond what the user may already see',

    `read_at`     TIMESTAMP       NULL,
    `expires_at`  TIMESTAMP       NULL,
    `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_notifications_uid` (`uid`),
    KEY `idx_notif_user_unread` (`user_id`, `read_at`, `created_at`) COMMENT 'The bell-icon badge query',
    KEY `idx_notif_tenant`      (`tenant_id`, `created_at`),
    KEY `idx_notif_cleanup`     (`expires_at`),
    CONSTRAINT `fk_notif_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
