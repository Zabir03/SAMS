-- 014_create_refresh_tokens.sql
-- Opaque 64-byte tokens, stored ONLY as SHA-256 hashes.
-- `replaced_by` builds the rotation chain; presenting a revoked token whose
-- family is still active is the classic stolen-token signal and revokes the
-- whole family (see TokenService reuse detection).

CREATE TABLE `refresh_tokens` (
    `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`    BIGINT UNSIGNED NULL,
    `user_id`      BIGINT UNSIGNED NOT NULL,
    `family_id`    CHAR(26)        NOT NULL COMMENT 'Constant across a rotation chain',
    `token_hash`   CHAR(64)        NOT NULL COMMENT 'SHA-256 of the raw token',
    `device_label` VARCHAR(120)    NULL,
    `device_hash`  CHAR(64)        NULL,
    `ip_address`   VARBINARY(16)   NULL,
    `user_agent`   VARCHAR(255)    NULL,
    `expires_at`   TIMESTAMP       NOT NULL,
    `revoked_at`   TIMESTAMP       NULL,
    `revoked_reason` VARCHAR(80)   NULL COMMENT 'rotated | logout | logout_all | reuse_detected | password_change | admin',
    `replaced_by`  BIGINT UNSIGNED NULL,
    `last_used_at` TIMESTAMP       NULL,
    `created_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_refresh_token_hash` (`token_hash`),
    KEY `idx_refresh_user`   (`user_id`, `revoked_at`, `expires_at`),
    KEY `idx_refresh_family` (`family_id`),
    KEY `idx_refresh_expiry` (`expires_at`) COMMENT 'Nightly pruning',
    CONSTRAINT `fk_refresh_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
