-- 016_create_password_resets.sql
-- Single-use, hashed, 60-minute tokens. Consuming one revokes every refresh
-- token for that user and bumps users.token_version.

CREATE TABLE `password_resets` (
    `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`  BIGINT UNSIGNED NULL,
    `user_id`    BIGINT UNSIGNED NOT NULL,
    `token_hash` CHAR(64)        NOT NULL,
    `ip_address` VARBINARY(16)   NULL,
    `user_agent` VARCHAR(255)    NULL,
    `expires_at` TIMESTAMP       NOT NULL,
    `used_at`    TIMESTAMP       NULL,
    `created_at` TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_reset_token_hash` (`token_hash`),
    KEY `idx_reset_user`   (`user_id`, `used_at`),
    KEY `idx_reset_expiry` (`expires_at`),
    CONSTRAINT `fk_reset_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
