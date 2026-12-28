-- 017_create_login_history.sql
-- Written on EVERY attempt, success or failure. user_id is nullable because a
-- failed attempt against an unknown address has no user to point at.
-- Never store the attempted password, not even hashed.

CREATE TABLE `login_history` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`      BIGINT UNSIGNED NULL,
    `user_id`        BIGINT UNSIGNED NULL,
    `identifier`     VARCHAR(191)    NOT NULL COMMENT 'Email/username as typed',
    `result`         ENUM('success','bad_password','unknown_user','locked','inactive',
                          'tenant_suspended','rate_limited','must_change_password','2fa_failed') NOT NULL,
    `ip_address`     VARBINARY(16)   NULL,
    `user_agent`     VARCHAR(255)    NULL,
    `device_hash`    CHAR(64)        NULL,
    `is_new_device`  TINYINT(1)      NOT NULL DEFAULT 0,
    `country`        CHAR(2)         NULL,
    `request_id`     CHAR(26)        NULL,
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    KEY `idx_login_user_time` (`user_id`, `created_at`),
    KEY `idx_login_ip_time`   (`ip_address`, `created_at`),
    KEY `idx_login_tenant`    (`tenant_id`, `created_at`),
    KEY `idx_login_result`    (`result`, `created_at`),
    CONSTRAINT `fk_login_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
