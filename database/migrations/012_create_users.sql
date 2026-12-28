-- 012_create_users.sql
-- ONE authentication table for all six roles. Profile detail lives in
-- students / faculty / guardians, which are 1:1 extensions of this row.
--
-- tenant_id is NULL ONLY for Super Admin. The CHECK constraint enforces that
-- pairing so a NULL tenant can never be used to escape scoping.
--
-- uq_users_tenant_id (tenant_id, id) is the COMPOSITE FK TARGET that lets child
-- tables declare FOREIGN KEY (tenant_id, user_id) -> users (tenant_id, id).
-- That is what makes cross-tenant references physically impossible in InnoDB.

CREATE TABLE `users` (
    `id`                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`                   CHAR(26)        NOT NULL,
    `tenant_id`             BIGINT UNSIGNED NULL,
    `role_id`               INT UNSIGNED    NOT NULL,

    `first_name`            VARCHAR(80)     NOT NULL,
    `middle_name`           VARCHAR(80)     NULL,
    `last_name`             VARCHAR(80)     NULL,
    `email`                 VARCHAR(191)    NOT NULL,
    `username`              VARCHAR(80)     NULL,
    `phone`                 VARCHAR(20)     NULL,
    `password_hash`         VARCHAR(255)    NOT NULL COMMENT 'Argon2id; bcrypt fallback',
    `avatar_path`           VARCHAR(255)    NULL,
    `gender`                ENUM('male','female','other','undisclosed') NULL,
    `date_of_birth`         DATE            NULL,

    `status`                ENUM('pending','active','inactive','locked') NOT NULL DEFAULT 'active',
    `email_verified_at`     TIMESTAMP       NULL,
    `must_change_password`  TINYINT(1)      NOT NULL DEFAULT 0,
    `password_changed_at`   TIMESTAMP       NULL,
    `token_version`         INT UNSIGNED    NOT NULL DEFAULT 1
                            COMMENT 'Bumped on password/role change; invalidates every issued JWT',

    `failed_attempts`       TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `locked_until`          TIMESTAMP       NULL,
    `last_login_at`         TIMESTAMP       NULL,
    `last_login_ip`         VARBINARY(16)   NULL COMMENT 'INET6_ATON storage',

    `two_factor_secret`     VARCHAR(255)    NULL COMMENT 'Encrypted at rest; UI deferred to Phase 12',
    `two_factor_enabled`    TINYINT(1)      NOT NULL DEFAULT 0,

    `locale`                VARCHAR(10)     NULL,
    `timezone`              VARCHAR(64)     NULL,
    `theme_preference`      ENUM('light','dark','system') NOT NULL DEFAULT 'system',

    `created_by`            BIGINT UNSIGNED NULL,
    `updated_by`            BIGINT UNSIGNED NULL,
    `created_at`            TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`            TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`            TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_uid`            (`uid`),
    UNIQUE KEY `uq_users_tenant_email`   (`tenant_id`, `email`),
    UNIQUE KEY `uq_users_tenant_username`(`tenant_id`, `username`),
    UNIQUE KEY `uq_users_tenant_id`      (`tenant_id`, `id`),
    KEY `idx_users_email_lookup` (`email`) COMMENT 'Pre-tenant login resolution',
    KEY `idx_users_tenant_role`  (`tenant_id`, `role_id`, `status`),
    KEY `idx_users_role`         (`role_id`),
    KEY `idx_users_deleted`      (`tenant_id`, `deleted_at`),

    CONSTRAINT `fk_users_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_users_role`
        FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE RESTRICT,
    -- role_id 1 is seeded as super_admin. Only that role may carry a NULL
    -- tenant_id; every other user must belong to a school.
    -- (MySQL does not accept COMMENT on a CHECK constraint, hence the note here.)
    CONSTRAINT `chk_users_platform_scope`
        CHECK (`tenant_id` IS NOT NULL OR `role_id` = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
