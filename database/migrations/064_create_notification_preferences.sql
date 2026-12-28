-- 064_create_notification_preferences.sql
-- Per-user, per-type channel toggles. Absent row = the system default applies,
-- so a new notification type does not require backfilling every user.

CREATE TABLE `notification_preferences` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`      BIGINT UNSIGNED NULL,
    `user_id`        BIGINT UNSIGNED NOT NULL,
    `type`           VARCHAR(80)     NOT NULL,
    `via_database`   TINYINT(1)      NOT NULL DEFAULT 1,
    `via_email`      TINYINT(1)      NOT NULL DEFAULT 1,
    `via_sms`        TINYINT(1)      NOT NULL DEFAULT 0,
    `digest`         ENUM('instant','daily','weekly','off') NOT NULL DEFAULT 'instant',
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_notif_pref` (`user_id`, `type`),
    CONSTRAINT `fk_notif_pref_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
