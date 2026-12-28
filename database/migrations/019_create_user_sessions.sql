-- 019_create_user_sessions.sql
-- Device/session tracking so a user can see "active devices" and log out others.
-- Distinct from refresh_tokens: one device may rotate through many tokens.

CREATE TABLE `user_sessions` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`            CHAR(26)        NOT NULL,
    `tenant_id`      BIGINT UNSIGNED NULL,
    `user_id`        BIGINT UNSIGNED NOT NULL,
    `family_id`      CHAR(26)        NOT NULL COMMENT 'Matches refresh_tokens.family_id',
    `device_label`   VARCHAR(120)    NULL COMMENT 'Chrome on Windows',
    `device_hash`    CHAR(64)        NULL,
    `ip_address`     VARBINARY(16)   NULL,
    `user_agent`     VARCHAR(255)    NULL,
    `last_active_at` TIMESTAMP       NULL,
    `revoked_at`     TIMESTAMP       NULL,
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sessions_uid` (`uid`),
    KEY `idx_sessions_user` (`user_id`, `revoked_at`, `last_active_at`),
    CONSTRAINT `fk_sessions_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
