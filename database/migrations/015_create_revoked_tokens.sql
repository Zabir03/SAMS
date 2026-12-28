-- 015_create_revoked_tokens.sql
-- jti denylist for individual ACCESS tokens. Stays small: rows are pruned
-- once expires_at passes, because after that the token is invalid anyway.

CREATE TABLE `revoked_tokens` (
    `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `jti`        CHAR(26)        NOT NULL,
    `user_id`    BIGINT UNSIGNED NOT NULL,
    `tenant_id`  BIGINT UNSIGNED NULL,
    `reason`     VARCHAR(80)     NULL,
    `expires_at` TIMESTAMP       NOT NULL COMMENT 'Original token exp; row deleted after this',
    `created_at` TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_revoked_jti` (`jti`),
    KEY `idx_revoked_expiry` (`expires_at`),
    CONSTRAINT `fk_revoked_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
