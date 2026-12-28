-- SAMS COMPLETE SCHEMA — all 78 tables, migrations 001-078
-- Multi-tenant School Attendance Management System
-- 141 foreign keys, 98 of them composite (tenant_id, x_id).
-- Validated: 0 errors, 0 warnings. NOT YET RUN against MySQL 8.

-- ===== migrations/001_create_migrations_table.sql =====
-- 001_create_migrations_table.sql
-- The migration ledger. Applied first, tracked by itself.
-- Platform scope (no tenant_id).

CREATE TABLE IF NOT EXISTS `migrations` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `filename`    VARCHAR(191) NOT NULL,
    `batch`       INT UNSIGNED NOT NULL,
    `checksum`    CHAR(64)     NOT NULL COMMENT 'SHA-256 of file contents; detects edited migrations',
    `executed_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `duration_ms` INT UNSIGNED NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_migrations_filename` (`filename`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/002_create_tenants.sql =====
-- 002_create_tenants.sql
-- The root of the multi-tenant model. One row = one school.
-- PLATFORM SCOPE: this table has no tenant_id; it defines tenants.
--
-- NOTE ON created_by: intentionally NOT a foreign key to `users`, because
-- `users` references `tenants` and a circular FK would make the migration
-- order impossible. Integrity is enforced in TenantProvisioningService.

CREATE TABLE `tenants` (
    `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`                 CHAR(26)        NOT NULL COMMENT 'ULID, public identifier used in all URLs/APIs',

    `name`                VARCHAR(150)    NOT NULL,
    `legal_name`          VARCHAR(200)    NULL,
    `code`                VARCHAR(20)     NOT NULL COMMENT 'Short human code, e.g. DPS-BLR',
    `subdomain`           VARCHAR(63)     NULL COMMENT 'Reserved for future per-school subdomains',

    `email`               VARCHAR(191)    NOT NULL,
    `phone`               VARCHAR(20)     NULL,
    `website`             VARCHAR(191)    NULL,

    `address_line1`       VARCHAR(191)    NULL,
    `address_line2`       VARCHAR(191)    NULL,
    `city`                VARCHAR(100)    NULL,
    `state`               VARCHAR(100)    NULL,
    `country`             CHAR(2)         NOT NULL DEFAULT 'IN',
    `postal_code`         VARCHAR(20)     NULL,

    `timezone`            VARCHAR(64)     NOT NULL DEFAULT 'Asia/Kolkata',
    `locale`              VARCHAR(10)     NOT NULL DEFAULT 'en',
    `currency`            CHAR(3)         NOT NULL DEFAULT 'INR',

    `board`               VARCHAR(50)     NULL COMMENT 'CBSE / ICSE / State / IB',
    `principal_name`      VARCHAR(150)    NULL,
    `established_year`    SMALLINT UNSIGNED NULL,

    `status`              ENUM('registered','active','grace','suspended','archived','rejected')
                          NOT NULL DEFAULT 'registered',
    `status_reason`       VARCHAR(255)    NULL,
    `onboarding_step`     TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0=none .. 5=complete',
    `approved_at`         TIMESTAMP       NULL,
    `activated_at`        TIMESTAMP       NULL,
    `suspended_at`        TIMESTAMP       NULL,
    `archived_at`         TIMESTAMP       NULL,

    `created_by`          BIGINT UNSIGNED NULL COMMENT 'users.id of the Super Admin who created it (no FK: circular)',
    `created_at`          TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`          TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`          TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tenants_uid`       (`uid`),
    UNIQUE KEY `uq_tenants_code`      (`code`),
    UNIQUE KEY `uq_tenants_subdomain` (`subdomain`),
    KEY `idx_tenants_status`  (`status`, `deleted_at`),
    KEY `idx_tenants_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/003_create_subscription_plans.sql =====
-- 003_create_subscription_plans.sql
-- PLATFORM SCOPE. Prices live here, never in PHP code.

CREATE TABLE `subscription_plans` (
    `id`               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)      NOT NULL,
    `name`             VARCHAR(80)   NOT NULL,
    `slug`             VARCHAR(80)   NOT NULL,
    `description`      TEXT          NULL,

    `price`            DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `currency`         CHAR(3)       NOT NULL DEFAULT 'INR',
    `tax_percent`      DECIMAL(5,2)  NOT NULL DEFAULT 18.00 COMMENT 'GST; applied at invoicing time',
    `setup_fee`        DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `maintenance_fee`  DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Configurable per brief section 28',

    `billing_cycle`    ENUM('monthly','quarterly','half_yearly','yearly','trial','custom') NOT NULL,
    `cycle_months`     TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `trial_days`       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `grace_days`       SMALLINT UNSIGNED NOT NULL DEFAULT 7,

    `is_public`        TINYINT(1)    NOT NULL DEFAULT 1 COMMENT 'Shown on the pricing page',
    `is_active`        TINYINT(1)    NOT NULL DEFAULT 1,
    `display_order`    SMALLINT UNSIGNED NOT NULL DEFAULT 0,

    `created_at`       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`       TIMESTAMP     NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_plans_uid`  (`uid`),
    UNIQUE KEY `uq_plans_slug` (`slug`),
    KEY `idx_plans_active` (`is_active`, `is_public`, `display_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/004_create_plan_features.sql =====
-- 004_create_plan_features.sql
-- PLATFORM SCOPE. Every subscription limit is a ROW here, never a constant in code.
-- limit_value = NULL means unlimited.

CREATE TABLE `plan_features` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `plan_id`      INT UNSIGNED NOT NULL,
    `feature_key`  VARCHAR(60)  NOT NULL COMMENT 'max_students, max_faculty, max_storage_mb, feature_sms, ...',
    `limit_value`  BIGINT       NULL     COMMENT 'NULL = unlimited; 0 = disabled; 1 = enabled for boolean features',
    `value_type`   ENUM('number','boolean') NOT NULL DEFAULT 'number',
    `label`        VARCHAR(120) NULL     COMMENT 'Display text for the pricing page',
    `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_plan_feature` (`plan_id`, `feature_key`),
    CONSTRAINT `fk_plan_features_plan`
        FOREIGN KEY (`plan_id`) REFERENCES `subscription_plans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/005_create_tenant_settings.sql =====
-- 005_create_tenant_settings.sql
-- TENANT SCOPE. Per-school configuration as key/value.
-- This is where the attendance percentage formula lives (risk #13 in the plan).

CREATE TABLE `tenant_settings` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`     BIGINT UNSIGNED NOT NULL,
    `setting_key`   VARCHAR(80)     NOT NULL,
    `setting_value` TEXT            NULL,
    `value_type`    ENUM('string','int','float','bool','json','date','time') NOT NULL DEFAULT 'string',
    `group_name`    VARCHAR(50)     NOT NULL DEFAULT 'general'
                    COMMENT 'general | attendance | academic | notification | security',
    `is_editable`   TINYINT(1)      NOT NULL DEFAULT 1 COMMENT '0 = Super Admin only',
    `updated_by`    BIGINT UNSIGNED NULL,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tenant_setting` (`tenant_id`, `setting_key`),
    KEY `idx_tenant_settings_group` (`tenant_id`, `group_name`),
    CONSTRAINT `fk_tenant_settings_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/006_create_tenant_branding.sql =====
-- 006_create_tenant_branding.sql
-- TENANT SCOPE. One row per school (1:1).

CREATE TABLE `tenant_branding` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,

    `logo_path`        VARCHAR(255) NULL,
    `logo_dark_path`   VARCHAR(255) NULL,
    `favicon_path`     VARCHAR(255) NULL,
    `login_banner_path` VARCHAR(255) NULL,
    `report_header_path` VARCHAR(255) NULL COMMENT 'Letterhead strip printed on PDF reports',

    `primary_color`    CHAR(7)  NOT NULL DEFAULT '#0d6efd',
    `accent_color`     CHAR(7)  NOT NULL DEFAULT '#6610f2',
    `sidebar_style`    ENUM('light','dark') NOT NULL DEFAULT 'dark',
    `default_theme`    ENUM('light','dark','system') NOT NULL DEFAULT 'system',

    `login_message`    VARCHAR(255) NULL,
    `report_footer`    VARCHAR(255) NULL,
    `email_signature`  TEXT NULL,

    `created_at`       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_branding_tenant` (`tenant_id`),
    CONSTRAINT `fk_branding_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/007_create_tenant_limits.sql =====
-- 007_create_tenant_limits.sql
-- TENANT SCOPE. Effective limits = plan_features resolved onto the tenant,
-- with optional Super Admin overrides for pilot / negotiated schools.
-- LimitEnforcer reads ONLY this table.

CREATE TABLE `tenant_limits` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`     BIGINT UNSIGNED NOT NULL,
    `feature_key`   VARCHAR(60)     NOT NULL,
    `limit_value`   BIGINT          NULL COMMENT 'NULL = unlimited',
    `source`        ENUM('plan','override') NOT NULL DEFAULT 'plan',
    `override_note` VARCHAR(255)    NULL,
    `override_by`   BIGINT UNSIGNED NULL,
    `expires_at`    TIMESTAMP       NULL COMMENT 'Temporary overrides revert to plan value',
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tenant_limit` (`tenant_id`, `feature_key`),
    CONSTRAINT `fk_tenant_limits_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/008_create_platform_settings.sql =====
-- 008_create_platform_settings.sql
-- PLATFORM SCOPE. Super Admin only. Secrets stay in .env, NOT here.

CREATE TABLE `platform_settings` (
    `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `setting_key`   VARCHAR(80)  NOT NULL,
    `setting_value` TEXT         NULL,
    `value_type`    ENUM('string','int','float','bool','json') NOT NULL DEFAULT 'string',
    `group_name`    VARCHAR(50)  NOT NULL DEFAULT 'general',
    `is_secret`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Masked in the UI and in API responses',
    `updated_by`    BIGINT UNSIGNED NULL,
    `created_at`    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_platform_setting` (`setting_key`),
    KEY `idx_platform_settings_group` (`group_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/009_create_roles.sql =====
-- 009_create_roles.sql
-- tenant_id NULL = system role (shared by every school, not editable by them).
-- tenant_id SET  = a school's own customised role.
-- This is why the unique key includes tenant_id: School A and School B may both
-- have a role called "Co-admin" with different permission sets.

CREATE TABLE `roles` (
    `id`           INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`          CHAR(26)        NOT NULL,
    `tenant_id`    BIGINT UNSIGNED NULL COMMENT 'NULL = system role',
    `name`         VARCHAR(80)     NOT NULL,
    `slug`         VARCHAR(80)     NOT NULL COMMENT 'super_admin, school_admin, co_admin, faculty, student, parent',
    `description`  VARCHAR(255)    NULL,
    `level`        TINYINT UNSIGNED NOT NULL DEFAULT 50
                   COMMENT 'Lower = more powerful. 0=super_admin,10=school_admin,20=co_admin,40=faculty,60=student,70=parent. A user may never assign a role of level lower than their own.',
    `is_system`    TINYINT(1)      NOT NULL DEFAULT 0 COMMENT 'System roles cannot be deleted or renamed',
    `is_editable`  TINYINT(1)      NOT NULL DEFAULT 1 COMMENT 'May a School Admin change its permissions?',
    `created_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`   TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_roles_uid`        (`uid`),
    UNIQUE KEY `uq_roles_tenant_slug` (`tenant_id`, `slug`),
    KEY `idx_roles_tenant` (`tenant_id`, `deleted_at`),
    CONSTRAINT `fk_roles_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/010_create_permissions.sql =====
-- 010_create_permissions.sql
-- PLATFORM SCOPE. Mirrored from config/permissions.php on every deploy.
-- The FILE is the source of truth; this table exists so roles can join against it.

CREATE TABLE `permissions` (
    `id`          SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `slug`        VARCHAR(80)  NOT NULL COMMENT 'resource.action, e.g. attendance.mark',
    `resource`    VARCHAR(40)  NOT NULL COMMENT 'attendance',
    `action`      VARCHAR(40)  NOT NULL COMMENT 'mark',
    `scope`       VARCHAR(20)  NULL     COMMENT 'assigned | own | children | NULL for full',
    `group_name`  VARCHAR(50)  NOT NULL COMMENT 'UI grouping on the role editor screen',
    `label`       VARCHAR(120) NOT NULL,
    `description` VARCHAR(255) NULL,
    `is_platform` TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = Super Admin only, never assignable to a school role',
    `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_permissions_slug` (`slug`),
    KEY `idx_permissions_group` (`group_name`, `resource`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/011_create_role_permissions.sql =====
-- 011_create_role_permissions.sql
-- Join table. tenant_id is denormalised here purely so the permission cache
-- can be invalidated per tenant without a join back to `roles`.

CREATE TABLE `role_permissions` (
    `id`            INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    `role_id`       INT UNSIGNED      NOT NULL,
    `permission_id` SMALLINT UNSIGNED NOT NULL,
    `tenant_id`     BIGINT UNSIGNED   NULL COMMENT 'Mirrors roles.tenant_id',
    `granted_by`    BIGINT UNSIGNED   NULL,
    `created_at`    TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_role_permission` (`role_id`, `permission_id`),
    KEY `idx_role_perms_tenant` (`tenant_id`),
    KEY `idx_role_perms_permission` (`permission_id`),
    CONSTRAINT `fk_role_perms_role`
        FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_role_perms_permission`
        FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/012_create_users.sql =====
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
    CONSTRAINT `chk_users_platform_scope`
        CHECK (`tenant_id` IS NOT NULL OR `role_id` = 1)
        COMMENT 'role_id 1 is seeded as super_admin; only it may have a NULL tenant'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/013_create_user_permissions.sql =====
-- 013_create_user_permissions.sql
-- Per-user overrides on top of the role. effect='revoke' beats effect='grant'.
-- Effective set = role permissions + grants - revokes.

CREATE TABLE `user_permissions` (
    `id`            BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    `tenant_id`     BIGINT UNSIGNED   NULL,
    `user_id`       BIGINT UNSIGNED   NOT NULL,
    `permission_id` SMALLINT UNSIGNED NOT NULL,
    `effect`        ENUM('grant','revoke') NOT NULL,
    `reason`        VARCHAR(255)      NULL,
    `granted_by`    BIGINT UNSIGNED   NULL,
    `expires_at`    TIMESTAMP         NULL COMMENT 'Temporary elevation, e.g. exam-week attendance correction',
    `created_at`    TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_permission` (`user_id`, `permission_id`),
    KEY `idx_user_perms_tenant` (`tenant_id`, `user_id`),
    CONSTRAINT `fk_user_perms_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_perms_permission`
        FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/014_create_refresh_tokens.sql =====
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

-- ===== migrations/015_create_revoked_tokens.sql =====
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

-- ===== migrations/016_create_password_resets.sql =====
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

-- ===== migrations/017_create_login_history.sql =====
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

-- ===== migrations/018_create_rate_limits.sql =====
-- 018_create_rate_limits.sql
-- PLATFORM SCOPE. Sliding-window counters for v1 (no Redis on shared hosting).
-- RateLimiterInterface means swapping this for Redis later touches one class.

CREATE TABLE `rate_limits` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `bucket_key`    VARCHAR(191)    NOT NULL COMMENT 'e.g. login:ip:1.2.3.4 | write:user:9812',
    `hits`          INT UNSIGNED    NOT NULL DEFAULT 1,
    `window_start`  TIMESTAMP       NOT NULL,
    `expires_at`    TIMESTAMP       NOT NULL,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rate_bucket` (`bucket_key`, `window_start`),
    KEY `idx_rate_expiry` (`expires_at`) COMMENT 'Hourly cleanup'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/019_create_user_sessions.sql =====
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

-- ===== migrations/020_create_subscriptions.sql =====
-- 020_create_subscriptions.sql
-- One row per subscription PERIOD, not one per tenant. History is preserved by
-- inserting a new row on renewal or plan change, never by overwriting.
-- The current subscription = the row with status IN ('trial','active','grace')
-- and the latest ends_at; a partial unique index would be ideal but MySQL lacks
-- them, so SubscriptionService guarantees at most one live row per tenant.

CREATE TABLE `subscriptions` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `plan_id`          INT UNSIGNED    NOT NULL,

    `status`           ENUM('pending','trial','active','grace','suspended','cancelled','expired','archived')
                       NOT NULL DEFAULT 'pending',
    `starts_at`        DATE            NOT NULL,
    `ends_at`          DATE            NOT NULL,
    `grace_ends_at`    DATE            NULL,
    `trial_ends_at`    DATE            NULL,

    `price`            DECIMAL(12,2)   NOT NULL COMMENT 'Snapshot of plan price at purchase; plan prices change, invoices must not',
    `tax_percent`      DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    `currency`         CHAR(3)         NOT NULL DEFAULT 'INR',

    `auto_renew`       TINYINT(1)      NOT NULL DEFAULT 1,
    `cancelled_at`     TIMESTAMP       NULL,
    `cancel_reason`    VARCHAR(255)    NULL,
    `suspended_at`     TIMESTAMP       NULL,
    `previous_subscription_id` BIGINT UNSIGNED NULL COMMENT 'Renewal / upgrade chain',

    `created_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_subscriptions_uid`       (`uid`),
    UNIQUE KEY `uq_subscriptions_tenant_id` (`tenant_id`, `id`),
    KEY `idx_subs_tenant_status` (`tenant_id`, `status`, `ends_at`),
    KEY `idx_subs_expiry_scan`   (`status`, `ends_at`) COMMENT 'Daily expiry cron',
    KEY `idx_subs_plan`          (`plan_id`),
    CONSTRAINT `fk_subs_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_subs_plan`
        FOREIGN KEY (`plan_id`) REFERENCES `subscription_plans` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_subs_dates` CHECK (`ends_at` >= `starts_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/021_create_invoices.sql =====
-- 021_create_invoices.sql
-- Financial records are IMMUTABLE once issued. Corrections happen by issuing a
-- credit note (a new row), never by editing an existing invoice.

CREATE TABLE `invoices` (
    `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`             CHAR(26)        NOT NULL,
    `tenant_id`       BIGINT UNSIGNED NOT NULL,
    `subscription_id` BIGINT UNSIGNED NULL,

    `invoice_no`      VARCHAR(40)     NOT NULL COMMENT 'SAMS/2026-27/000123 - generated sequentially, never reused',
    `type`            ENUM('subscription','renewal','upgrade','addon','manual','credit_note') NOT NULL DEFAULT 'subscription',

    `period_start`    DATE            NULL,
    `period_end`      DATE            NULL,
    `issue_date`      DATE            NOT NULL,
    `due_date`        DATE            NOT NULL,

    `subtotal`        DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
    `discount`        DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
    `tax_percent`     DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    `tax_amount`      DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
    `total`           DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
    `amount_paid`     DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
    `currency`        CHAR(3)         NOT NULL DEFAULT 'INR',

    `status`          ENUM('draft','issued','partially_paid','paid','overdue','void','refunded')
                      NOT NULL DEFAULT 'draft',
    `paid_at`         TIMESTAMP       NULL,
    `voided_at`       TIMESTAMP       NULL,

    `billing_name`    VARCHAR(200)    NULL COMMENT 'Snapshot at issue time',
    `billing_address` TEXT            NULL,
    `billing_gstin`   VARCHAR(20)     NULL,
    `notes`           TEXT            NULL,
    `pdf_path`        VARCHAR(255)    NULL,

    `created_at`      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_invoices_uid`       (`uid`),
    UNIQUE KEY `uq_invoices_number`    (`invoice_no`),
    UNIQUE KEY `uq_invoices_tenant_id` (`tenant_id`, `id`),
    KEY `idx_invoices_tenant_status` (`tenant_id`, `status`, `due_date`),
    KEY `idx_invoices_overdue_scan`  (`status`, `due_date`),
    CONSTRAINT `fk_invoices_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_invoices_subscription`
        FOREIGN KEY (`subscription_id`) REFERENCES `subscriptions` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/022_create_invoice_items.sql =====
-- 022_create_invoice_items.sql

CREATE TABLE `invoice_items` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`     BIGINT UNSIGNED NOT NULL,
    `invoice_id`    BIGINT UNSIGNED NOT NULL,
    `description`   VARCHAR(255)    NOT NULL,
    `hsn_sac`       VARCHAR(20)     NULL COMMENT 'Indian tax classification code',
    `quantity`      DECIMAL(10,2)   NOT NULL DEFAULT 1.00,
    `unit_price`    DECIMAL(12,2)   NOT NULL,
    `discount`      DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
    `tax_percent`   DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    `line_total`    DECIMAL(12,2)   NOT NULL,
    `display_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    KEY `idx_invoice_items_invoice` (`tenant_id`, `invoice_id`),
    -- COMPOSITE FK: an item can never attach to another tenant's invoice.
    CONSTRAINT `fk_invoice_items_invoice`
        FOREIGN KEY (`tenant_id`, `invoice_id`) REFERENCES `invoices` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/023_create_payments.sql =====
-- 023_create_payments.sql
-- NO raw card data is ever stored here. Checkout is hosted by the gateway,
-- which keeps SAMS in PCI-DSS SAQ-A scope only.
-- uq_payments_gateway_payment is the second of three duplicate-payment guards.

CREATE TABLE `payments` (
    `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`                CHAR(26)        NOT NULL,
    `tenant_id`          BIGINT UNSIGNED NOT NULL,
    `invoice_id`         BIGINT UNSIGNED NULL,
    `subscription_id`    BIGINT UNSIGNED NULL,

    `gateway`            VARCHAR(30)     NOT NULL COMMENT 'razorpay | stripe | manual',
    `gateway_order_id`   VARCHAR(120)    NULL,
    `gateway_payment_id` VARCHAR(120)    NULL,
    `gateway_signature`  VARCHAR(255)    NULL,
    `idempotency_key`    CHAR(36)        NULL,

    `amount`             DECIMAL(12,2)   NOT NULL,
    `currency`           CHAR(3)         NOT NULL DEFAULT 'INR',
    `status`             ENUM('created','pending','authorized','captured','failed','refunded','partially_refunded')
                         NOT NULL DEFAULT 'created',
    `method`             VARCHAR(40)     NULL COMMENT 'upi | card | netbanking | wallet | neft | cheque',
    `failure_reason`     VARCHAR(255)    NULL,

    `verified_at`        TIMESTAMP       NULL COMMENT 'Set only after SERVER-SIDE verification',
    `verified_source`    ENUM('callback','webhook','reconciliation','manual') NULL,
    `paid_at`            TIMESTAMP       NULL,
    `refunded_amount`    DECIMAL(12,2)   NOT NULL DEFAULT 0.00,

    `reference_no`       VARCHAR(120)    NULL COMMENT 'Cheque/NEFT reference for manual payments',
    `approved_by`        BIGINT UNSIGNED NULL COMMENT 'Super Admin who approved a manual payment',
    `gateway_response`   JSON            NULL COMMENT 'Sanitised payload for dispute resolution',

    `created_by`         BIGINT UNSIGNED NULL,
    `created_at`         TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`         TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_payments_uid`             (`uid`),
    UNIQUE KEY `uq_payments_gateway_payment` (`gateway`, `gateway_payment_id`),
    UNIQUE KEY `uq_payments_idempotency`     (`idempotency_key`),
    KEY `idx_payments_tenant`  (`tenant_id`, `status`, `created_at`),
    KEY `idx_payments_invoice` (`tenant_id`, `invoice_id`),
    KEY `idx_payments_order`   (`gateway_order_id`),
    CONSTRAINT `fk_payments_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_payments_invoice`
        FOREIGN KEY (`tenant_id`, `invoice_id`) REFERENCES `invoices` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_payments_subscription`
        FOREIGN KEY (`subscription_id`) REFERENCES `subscriptions` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/024_create_payment_webhooks.sql =====
-- 024_create_payment_webhooks.sql
-- PLATFORM SCOPE. The idempotency store: UNIQUE(gateway, event_id) means a
-- replayed webhook is physically unable to be processed twice.
-- The RAW body is kept because HMAC must be verified over raw bytes, and a
-- dispute six months later needs the original payload.

CREATE TABLE `payment_webhooks` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `gateway`          VARCHAR(30)     NOT NULL,
    `event_id`         VARCHAR(120)    NOT NULL COMMENT 'Gateway event identifier',
    `event_type`       VARCHAR(80)     NOT NULL,
    `signature_valid`  TINYINT(1)      NOT NULL DEFAULT 0,
    `raw_payload`      MEDIUMTEXT      NOT NULL,
    `headers`          JSON            NULL,
    `ip_address`       VARBINARY(16)   NULL,

    `tenant_id`        BIGINT UNSIGNED NULL COMMENT 'Resolved after parsing; NULL if unmatched',
    `payment_id`       BIGINT UNSIGNED NULL,

    `status`           ENUM('received','processed','ignored','failed','invalid_signature') NOT NULL DEFAULT 'received',
    `processed_at`     TIMESTAMP       NULL,
    `attempts`         TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `error_message`    VARCHAR(500)    NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_webhook_event` (`gateway`, `event_id`),
    KEY `idx_webhook_status` (`status`, `created_at`),
    KEY `idx_webhook_tenant` (`tenant_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/025_create_subscription_events.sql =====
-- 025_create_subscription_events.sql
-- Append-only trail of every state transition. Answers "why was this school
-- suspended on 14 March" without guesswork.

CREATE TABLE `subscription_events` (
    `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`       BIGINT UNSIGNED NOT NULL,
    `subscription_id` BIGINT UNSIGNED NULL,
    `event`           ENUM('created','trial_started','activated','renewed','plan_changed',
                           'payment_received','payment_failed','entered_grace','suspended',
                           'reactivated','cancelled','expired','archived','limit_overridden') NOT NULL,
    `from_status`     VARCHAR(30)     NULL,
    `to_status`       VARCHAR(30)     NULL,
    `actor_id`        BIGINT UNSIGNED NULL COMMENT 'NULL = system/cron',
    `actor_type`      ENUM('user','system','webhook') NOT NULL DEFAULT 'system',
    `metadata`        JSON            NULL,
    `note`            VARCHAR(255)    NULL,
    `created_at`      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    KEY `idx_sub_events_tenant` (`tenant_id`, `created_at`),
    KEY `idx_sub_events_sub`    (`subscription_id`, `created_at`),
    CONSTRAINT `fk_sub_events_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_sub_events_sub`
        FOREIGN KEY (`subscription_id`) REFERENCES `subscriptions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/026_create_academic_years.sql =====
-- 026_create_academic_years.sql
-- TENANT SCOPE. Every academic record is anchored to a year, which is what
-- makes promotion, historical attendance and year-on-year reports possible.
-- is_current is enforced single-per-tenant by AcademicYearService (MySQL has
-- no partial unique index).

CREATE TABLE `academic_years` (
    `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`         CHAR(26)        NOT NULL,
    `tenant_id`   BIGINT UNSIGNED NOT NULL,
    `name`        VARCHAR(20)     NOT NULL COMMENT '2026-27',
    `start_date`  DATE            NOT NULL,
    `end_date`    DATE            NOT NULL,
    `is_current`  TINYINT(1)      NOT NULL DEFAULT 0,
    `is_locked`   TINYINT(1)      NOT NULL DEFAULT 0
                  COMMENT 'Locked years reject all writes: attendance, enrolment, marks',
    `locked_at`   TIMESTAMP       NULL,
    `locked_by`   BIGINT UNSIGNED NULL,
    `created_by`  BIGINT UNSIGNED NULL,
    `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`  TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_years_uid`         (`uid`),
    UNIQUE KEY `uq_years_tenant_name` (`tenant_id`, `name`),
    UNIQUE KEY `uq_years_tenant_id`   (`tenant_id`, `id`),
    KEY `idx_years_tenant_current` (`tenant_id`, `is_current`, `deleted_at`),
    CONSTRAINT `fk_years_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_years_dates` CHECK (`end_date` > `start_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/027_create_classes.sql =====
-- 027_create_classes.sql
-- Classes 8-12. Deliberately NOT tied to an academic year: a class is a
-- structural concept that persists across years. The YEAR lives on the
-- enrolment, the timetable and the attendance session.

CREATE TABLE `classes` (
    `id`             INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`            CHAR(26)        NOT NULL,
    `tenant_id`      BIGINT UNSIGNED NOT NULL,
    `name`           VARCHAR(50)     NOT NULL COMMENT 'Class 8, Class 11',
    `short_name`     VARCHAR(20)     NULL COMMENT 'VIII, XI',
    `numeric_level`  TINYINT UNSIGNED NOT NULL COMMENT '8..12; drives promotion order',
    `has_streams`    TINYINT(1)      NOT NULL DEFAULT 0 COMMENT '1 for classes 11 and 12',
    `description`    VARCHAR(255)    NULL,
    `display_order`  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active`      TINYINT(1)      NOT NULL DEFAULT 1,
    `created_by`     BIGINT UNSIGNED NULL,
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`     TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_classes_uid`         (`uid`),
    UNIQUE KEY `uq_classes_tenant_name` (`tenant_id`, `name`),
    UNIQUE KEY `uq_classes_tenant_id`   (`tenant_id`, `id`),
    KEY `idx_classes_tenant_active` (`tenant_id`, `is_active`, `display_order`),
    KEY `idx_classes_level`         (`tenant_id`, `numeric_level`),
    CONSTRAINT `fk_classes_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/028_create_streams.sql =====
-- 028_create_streams.sql
-- Science / Commerce / Arts. A school may add its own (e.g. Vocational).

CREATE TABLE `streams` (
    `id`            INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`           CHAR(26)        NOT NULL,
    `tenant_id`     BIGINT UNSIGNED NOT NULL,
    `name`          VARCHAR(50)     NOT NULL,
    `code`          VARCHAR(20)     NULL COMMENT 'SCI, COM, ART',
    `description`   VARCHAR(255)    NULL,
    `display_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active`     TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`    TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_streams_uid`         (`uid`),
    UNIQUE KEY `uq_streams_tenant_name` (`tenant_id`, `name`),
    UNIQUE KEY `uq_streams_tenant_id`   (`tenant_id`, `id`),
    KEY `idx_streams_tenant_active` (`tenant_id`, `is_active`),
    CONSTRAINT `fk_streams_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/029_create_class_streams.sql =====
-- 029_create_class_streams.sql
-- Which streams a class offers. Class 8-10 will have no rows here.
-- Both FKs are composite: a class in School A cannot be linked to a stream
-- in School B, even if the application code is wrong.

CREATE TABLE `class_streams` (
    `id`         INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `tenant_id`  BIGINT UNSIGNED NOT NULL,
    `class_id`   INT UNSIGNED    NOT NULL,
    `stream_id`  INT UNSIGNED    NOT NULL,
    `is_active`  TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_class_stream` (`tenant_id`, `class_id`, `stream_id`),
    KEY `idx_class_streams_stream` (`tenant_id`, `stream_id`),
    CONSTRAINT `fk_class_streams_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_class_streams_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/030_create_rooms.sql =====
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

-- ===== migrations/031_create_subjects.sql =====
-- 031_create_subjects.sql
-- Subjects are school-owned, not global: one school's "Mathematics" is a
-- different row from another's. Seeded with the defaults from the brief
-- (Physics, Chemistry, Biology, Maths, Accountancy, Economics, Business
-- Studies, History, Geography, Political Science, Sociology) per tenant.

CREATE TABLE `subjects` (
    `id`              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`             CHAR(26)        NOT NULL,
    `tenant_id`       BIGINT UNSIGNED NOT NULL,
    `name`            VARCHAR(100)    NOT NULL,
    `code`            VARCHAR(20)     NOT NULL COMMENT 'PHY, CHE, MAT',
    `type`            ENUM('core','elective','practical','language','co_curricular') NOT NULL DEFAULT 'core',
    `has_practical`   TINYINT(1)      NOT NULL DEFAULT 0,
    `track_attendance` TINYINT(1)     NOT NULL DEFAULT 1
                      COMMENT '0 for subjects where only daily attendance is taken',
    `description`     VARCHAR(255)    NULL,
    `display_order`   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active`       TINYINT(1)      NOT NULL DEFAULT 1,
    `created_by`      BIGINT UNSIGNED NULL,
    `created_at`      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`      TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_subjects_uid`         (`uid`),
    UNIQUE KEY `uq_subjects_tenant_code` (`tenant_id`, `code`),
    UNIQUE KEY `uq_subjects_tenant_id`   (`tenant_id`, `id`),
    KEY `idx_subjects_tenant_active` (`tenant_id`, `is_active`, `display_order`),
    CONSTRAINT `fk_subjects_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/032_create_faculty.sql =====
-- 032_create_faculty.sql
-- TENANT SCOPE. 1:1 extension of `users`. Login, name, email and password live
-- on the user row; only employment detail lives here.
-- Created BEFORE `sections` because a section points at its class teacher.

CREATE TABLE `faculty` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `user_id`          BIGINT UNSIGNED NOT NULL,

    `employee_code`    VARCHAR(30)     NOT NULL COMMENT 'Unique Faculty ID per brief section 11',
    `designation`      VARCHAR(80)     NULL COMMENT 'PGT / TGT / Lecturer',
    `department`       VARCHAR(80)     NULL,
    `qualification`    VARCHAR(191)    NULL,
    `specialization`   VARCHAR(191)    NULL,
    `experience_years` DECIMAL(4,1)    NULL,

    `employment_type`  ENUM('permanent','contract','probation','part_time','visiting') NOT NULL DEFAULT 'permanent',
    `joining_date`     DATE            NULL,
    `relieving_date`   DATE            NULL,
    `status`           ENUM('active','on_leave','suspended','resigned','retired') NOT NULL DEFAULT 'active',

    `can_mark_attendance` TINYINT(1)   NOT NULL DEFAULT 1,
    `can_correct_attendance` TINYINT(1) NOT NULL DEFAULT 0
                       COMMENT 'Fine-grained switch on top of the attendance.correct permission',
    `correction_window_hours` SMALLINT UNSIGNED NULL
                       COMMENT 'NULL = use the school default from tenant_settings',

    `emergency_contact` VARCHAR(20)    NULL,
    `blood_group`      VARCHAR(5)      NULL,
    `address`          TEXT            NULL,

    `created_by`       BIGINT UNSIGNED NULL,
    `updated_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`       TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_faculty_uid`         (`uid`),
    UNIQUE KEY `uq_faculty_tenant_code` (`tenant_id`, `employee_code`),
    UNIQUE KEY `uq_faculty_user`        (`user_id`),
    UNIQUE KEY `uq_faculty_tenant_id`   (`tenant_id`, `id`),
    KEY `idx_faculty_tenant_status` (`tenant_id`, `status`, `deleted_at`),
    CONSTRAINT `fk_faculty_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_faculty_user`
        FOREIGN KEY (`tenant_id`, `user_id`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/033_create_sections.sql =====
-- 033_create_sections.sql
-- TENANT SCOPE. Section A/B/C within a class. class_teacher_id is nullable
-- because a section may exist before a teacher is assigned, and the FK is
-- ON DELETE RESTRICT on both refs: a COMPOSITE fk cannot use SET NULL, because
-- MySQL would have to null tenant_id too (error 1830). Faculty and rooms are
-- soft-deleted anyway, so RESTRICT is the correct semantic regardless.

CREATE TABLE `sections` (
    `id`               INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `class_id`         INT UNSIGNED    NOT NULL,
    `stream_id`        INT UNSIGNED    NULL COMMENT 'Set for stream-specific sections, e.g. 11-A Science',

    `stream_key`       INT UNSIGNED    GENERATED ALWAYS AS (IFNULL(`stream_id`, 0)) STORED
                       COMMENT 'NULL-safe stream for the unique key; NULL stream_id would otherwise permit duplicate section names',

    `name`             VARCHAR(30)     NOT NULL COMMENT 'A',
    `capacity`         SMALLINT UNSIGNED NULL,
    `class_teacher_id` BIGINT UNSIGNED NULL,
    `room_id`          INT UNSIGNED    NULL COMMENT 'Home room',
    `display_order`    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1)      NOT NULL DEFAULT 1,

    `created_by`       BIGINT UNSIGNED NULL,
    `updated_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`       TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sections_uid`   (`uid`),
    UNIQUE KEY `uq_sections_name`  (`tenant_id`, `class_id`, `stream_key`, `name`),
    UNIQUE KEY `uq_sections_tenant_id` (`tenant_id`, `id`),
    KEY `idx_sections_tenant_class` (`tenant_id`, `class_id`, `is_active`),
    KEY `idx_sections_teacher`      (`tenant_id`, `class_teacher_id`),
    CONSTRAINT `fk_sections_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sections_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sections_teacher`
        FOREIGN KEY (`tenant_id`, `class_teacher_id`) REFERENCES `faculty` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sections_room`
        FOREIGN KEY (`tenant_id`, `room_id`) REFERENCES `rooms` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/034_create_students.sql =====
-- 034_create_students.sql
-- TENANT SCOPE. 1:1 extension of `users`. The CURRENT class/section/stream live
-- here for fast lookups; the full history lives in student_enrollments.
-- Soft delete only - attendance history must never be orphaned.

CREATE TABLE `students` (
    `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`               CHAR(26)        NOT NULL,
    `tenant_id`         BIGINT UNSIGNED NOT NULL,
    `user_id`           BIGINT UNSIGNED NOT NULL,

    `admission_no`      VARCHAR(30)     NOT NULL,
    `roll_no`           VARCHAR(20)     NULL COMMENT 'Unique within class+section+year',
    `academic_year_id`  INT UNSIGNED    NOT NULL COMMENT 'Current year',
    `class_id`          INT UNSIGNED    NOT NULL,
    `section_id`        INT UNSIGNED    NOT NULL,
    `stream_id`         INT UNSIGNED    NULL COMMENT 'Only for classes 11-12',

    `admission_date`    DATE            NULL,
    `date_of_birth`     DATE            NULL,
    `gender`            ENUM('male','female','other','undisclosed') NULL,
    `blood_group`       VARCHAR(5)      NULL,
    `nationality`       VARCHAR(50)     NULL,
    `religion`          VARCHAR(50)     NULL,
    `category`          VARCHAR(30)     NULL COMMENT 'General / OBC / SC / ST - required by Indian boards',
    `mother_tongue`     VARCHAR(50)     NULL,

    `address_line1`     VARCHAR(191)    NULL,
    `address_line2`     VARCHAR(191)    NULL,
    `city`              VARCHAR(100)    NULL,
    `state`             VARCHAR(100)    NULL,
    `postal_code`       VARCHAR(20)     NULL,
    `emergency_contact` VARCHAR(20)     NULL,
    `medical_notes`     TEXT            NULL COMMENT 'Allergies etc. Sensitive - restricted by permission',

    `previous_school`   VARCHAR(191)    NULL,
    `transport_mode`    ENUM('own','school_bus','public','walk') NULL,
    `hostel_resident`   TINYINT(1)      NOT NULL DEFAULT 0,

    `status`            ENUM('active','inactive','alumni','transferred','left','suspended') NOT NULL DEFAULT 'active',
    `status_changed_at` TIMESTAMP       NULL,
    `left_date`         DATE            NULL,
    `left_reason`       VARCHAR(255)    NULL,

    `created_by`        BIGINT UNSIGNED NULL,
    `updated_by`        BIGINT UNSIGNED NULL,
    `deleted_by`        BIGINT UNSIGNED NULL,
    `created_at`        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`        TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_students_uid`            (`uid`),
    UNIQUE KEY `uq_students_tenant_admission` (`tenant_id`, `admission_no`),
    UNIQUE KEY `uq_students_user`           (`user_id`),
    UNIQUE KEY `uq_students_tenant_id`      (`tenant_id`, `id`),
    UNIQUE KEY `uq_students_roll`           (`tenant_id`, `academic_year_id`, `class_id`, `section_id`, `roll_no`),
    KEY `idx_students_tenant_class_section` (`tenant_id`, `class_id`, `section_id`, `status`),
    KEY `idx_students_tenant_year`          (`tenant_id`, `academic_year_id`, `status`),
    KEY `idx_students_tenant_status`        (`tenant_id`, `status`, `deleted_at`),
    KEY `idx_students_stream`               (`tenant_id`, `stream_id`),

    CONSTRAINT `fk_students_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_students_user`
        FOREIGN KEY (`tenant_id`, `user_id`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_students_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_students_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_students_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_students_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/035_create_guardians.sql =====
-- 035_create_guardians.sql
-- TENANT SCOPE. 1:1 extension of `users` for the Parent role.
-- One guardian may have several children (see parent_students), and a child may
-- have several guardians. Neither side is 1:1, which is why this is not a
-- column on `students`.

CREATE TABLE `guardians` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`            CHAR(26)        NOT NULL,
    `tenant_id`      BIGINT UNSIGNED NOT NULL,
    `user_id`        BIGINT UNSIGNED NOT NULL,

    `occupation`     VARCHAR(100)    NULL,
    `organization`   VARCHAR(150)    NULL,
    `annual_income`  DECIMAL(12,2)   NULL COMMENT 'Optional; some boards require it for scholarships',
    `qualification`  VARCHAR(100)    NULL,
    `phone_alt`      VARCHAR(20)     NULL,
    `whatsapp`       VARCHAR(20)     NULL,

    `address_line1`  VARCHAR(191)    NULL,
    `address_line2`  VARCHAR(191)    NULL,
    `city`           VARCHAR(100)    NULL,
    `state`          VARCHAR(100)    NULL,
    `postal_code`    VARCHAR(20)     NULL,

    `id_proof_type`  VARCHAR(40)     NULL,
    `id_proof_last4` CHAR(4)         NULL COMMENT 'Last 4 digits ONLY. Never store a full government ID.',

    `created_by`     BIGINT UNSIGNED NULL,
    `updated_by`     BIGINT UNSIGNED NULL,
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`     TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_guardians_uid`       (`uid`),
    UNIQUE KEY `uq_guardians_user`      (`user_id`),
    UNIQUE KEY `uq_guardians_tenant_id` (`tenant_id`, `id`),
    KEY `idx_guardians_tenant` (`tenant_id`, `deleted_at`),
    CONSTRAINT `fk_guardians_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_guardians_user`
        FOREIGN KEY (`tenant_id`, `user_id`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/036_create_parent_students.sql =====
-- 036_create_parent_students.sql
-- THE PARENT AUTHORIZATION TABLE. Every parent-facing query joins through here.
-- If a row does not exist, the parent cannot see that child - no permission
-- setting can override it, because this is a record-level check in the service
-- layer, not a coarse permission.

CREATE TABLE `parent_students` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `guardian_id`      BIGINT UNSIGNED NOT NULL,
    `student_id`       BIGINT UNSIGNED NOT NULL,

    `relation`         ENUM('father','mother','guardian','grandparent','sibling','other') NOT NULL,
    `is_primary`       TINYINT(1)      NOT NULL DEFAULT 0 COMMENT 'Primary contact for alerts',
    `can_apply_leave`  TINYINT(1)      NOT NULL DEFAULT 1,
    `can_view_reports` TINYINT(1)      NOT NULL DEFAULT 1,
    `receives_alerts`  TINYINT(1)      NOT NULL DEFAULT 1,
    `is_emergency_contact` TINYINT(1)  NOT NULL DEFAULT 0,

    `created_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_parent_student` (`tenant_id`, `guardian_id`, `student_id`),
    KEY `idx_ps_student`  (`tenant_id`, `student_id`),
    KEY `idx_ps_guardian` (`tenant_id`, `guardian_id`),
    CONSTRAINT `fk_ps_guardian`
        FOREIGN KEY (`tenant_id`, `guardian_id`) REFERENCES `guardians` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ps_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/037_create_student_enrollments.sql =====
-- 037_create_student_enrollments.sql
-- One row per student per academic year. This is the HISTORY table that makes
-- promotion, transfer and "what was this student's attendance in Class 9"
-- answerable. students.class_id is only a cached copy of the current row.

CREATE TABLE `student_enrollments` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `student_id`       BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,
    `class_id`         INT UNSIGNED    NOT NULL,
    `section_id`       INT UNSIGNED    NOT NULL,
    `stream_id`        INT UNSIGNED    NULL,
    `roll_no`          VARCHAR(20)     NULL,

    `enrolled_on`      DATE            NOT NULL,
    `ended_on`         DATE            NULL,
    `result`           ENUM('ongoing','promoted','retained','transferred','left','passed_out')
                       NOT NULL DEFAULT 'ongoing',
    `result_note`      VARCHAR(255)    NULL,
    `attendance_percent` DECIMAL(5,2)  NULL COMMENT 'Frozen at year end for the permanent record',

    `promoted_by`      BIGINT UNSIGNED NULL,
    `promoted_at`      TIMESTAMP       NULL,
    `created_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_enroll_uid`  (`uid`),
    UNIQUE KEY `uq_enroll_year` (`tenant_id`, `student_id`, `academic_year_id`),
    KEY `idx_enroll_student`    (`tenant_id`, `student_id`, `academic_year_id`),
    KEY `idx_enroll_class_year` (`tenant_id`, `academic_year_id`, `class_id`, `section_id`),
    CONSTRAINT `fk_enroll_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_enroll_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_enroll_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_enroll_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_enroll_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/038_create_class_subjects.sql =====
-- 038_create_class_subjects.sql
-- Which subjects a class (and stream) studies in a given year.
-- stream_id is nullable for classes 8-10, which have no streams. Because MySQL
-- treats NULLs as distinct in a UNIQUE key, a generated `stream_key` column is
-- used in the unique constraint so that (class, subject, NULL stream) cannot be
-- inserted twice. The same trick is used throughout the attendance module.

CREATE TABLE `class_subjects` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,
    `class_id`         INT UNSIGNED    NOT NULL,
    `stream_id`        INT UNSIGNED    NULL,
    `subject_id`       INT UNSIGNED    NOT NULL,

    `stream_key`       INT UNSIGNED    GENERATED ALWAYS AS (IFNULL(`stream_id`, 0)) STORED
                       COMMENT 'NULL-safe stream for the unique key',

    `is_mandatory`     TINYINT(1)      NOT NULL DEFAULT 1,
    `weekly_periods`   TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Used to validate the timetable',
    `max_marks`        SMALLINT UNSIGNED NULL,
    `pass_marks`       SMALLINT UNSIGNED NULL,
    `track_attendance` TINYINT(1)      NOT NULL DEFAULT 1
                       COMMENT '0 for subjects like Library that are timetabled but not attendance-tracked',
    `display_order`    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1)      NOT NULL DEFAULT 1,

    `created_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_class_subject` (`tenant_id`, `academic_year_id`, `class_id`, `stream_key`, `subject_id`),
    KEY `idx_cs_lookup`  (`tenant_id`, `academic_year_id`, `class_id`, `is_active`),
    KEY `idx_cs_subject` (`tenant_id`, `subject_id`),
    CONSTRAINT `fk_cs_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cs_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cs_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cs_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/039_create_faculty_subjects.sql =====
-- 039_create_faculty_subjects.sql
-- What a teacher is QUALIFIED to teach. This is a capability list used to
-- populate dropdowns and validate assignments. It grants NO access by itself -
-- access comes only from faculty_assignments.

CREATE TABLE `faculty_subjects` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`      BIGINT UNSIGNED NOT NULL,
    `faculty_id`     BIGINT UNSIGNED NOT NULL,
    `subject_id`     INT UNSIGNED    NOT NULL,
    `proficiency`    ENUM('primary','secondary','support') NOT NULL DEFAULT 'primary',
    `max_level`      TINYINT UNSIGNED NULL COMMENT 'Highest class level they may teach this subject at',
    `created_by`     BIGINT UNSIGNED NULL,
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_faculty_subject` (`tenant_id`, `faculty_id`, `subject_id`),
    KEY `idx_fs_subject` (`tenant_id`, `subject_id`),
    CONSTRAINT `fk_fs_faculty`
        FOREIGN KEY (`tenant_id`, `faculty_id`) REFERENCES `faculty` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_fs_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/040_create_faculty_assignments.sql =====
-- 040_create_faculty_assignments.sql
--
-- ============================================================================
-- THE AUTHORIZATION SPINE OF THE ENTIRE APPLICATION.
-- ============================================================================
-- Every faculty action is checked twice:
--   1. Does the user hold the permission?          (PermissionMiddleware)
--   2. Does a row exist HERE for this class/section/subject/year?  (service)
-- A teacher with attendance.mark still cannot mark a class absent from this
-- table. This is the table that actually prevents IDOR for faculty; the
-- permission alone never does.
--
-- subject_id is NULL for a class_teacher assignment (daily attendance, whole
-- class, no subject), so `subject_key` provides a NULL-safe unique constraint.
-- ============================================================================

CREATE TABLE `faculty_assignments` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,
    `faculty_id`       BIGINT UNSIGNED NOT NULL,
    `class_id`         INT UNSIGNED    NOT NULL,
    `section_id`       INT UNSIGNED    NOT NULL,
    `subject_id`       INT UNSIGNED    NULL COMMENT 'NULL = class-teacher (daily) assignment',

    `subject_key`      INT UNSIGNED    GENERATED ALWAYS AS (IFNULL(`subject_id`, 0)) STORED,

    `role`             ENUM('subject_teacher','class_teacher','assistant','substitute') NOT NULL DEFAULT 'subject_teacher',
    `can_mark_attendance` TINYINT(1)   NOT NULL DEFAULT 1,
    `can_upload_material` TINYINT(1)   NOT NULL DEFAULT 1,
    `can_create_assignment` TINYINT(1) NOT NULL DEFAULT 1,

    `effective_from`   DATE            NULL COMMENT 'Substitutes and mid-year changes',
    `effective_to`     DATE            NULL,
    `is_active`        TINYINT(1)      NOT NULL DEFAULT 1,

    `assigned_by`      BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_fa_uid` (`uid`),
    UNIQUE KEY `uq_fa_unique`
        (`tenant_id`, `academic_year_id`, `faculty_id`, `class_id`, `section_id`, `subject_key`),
    UNIQUE KEY `uq_fa_tenant_id` (`tenant_id`, `id`),
    KEY `idx_fa_lookup`  (`tenant_id`, `faculty_id`, `academic_year_id`, `is_active`)
        COMMENT 'Hit on EVERY faculty request - must stay fast',
    KEY `idx_fa_class`   (`tenant_id`, `academic_year_id`, `class_id`, `section_id`, `subject_key`),
    KEY `idx_fa_subject` (`tenant_id`, `subject_id`),

    CONSTRAINT `fk_fa_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_fa_faculty`
        FOREIGN KEY (`tenant_id`, `faculty_id`) REFERENCES `faculty` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_fa_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_fa_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_fa_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/041_create_student_subjects.sql =====
-- 041_create_student_subjects.sql
-- Elective choices. A Science student taking Biology but not Computer Science
-- must not appear on the Computer Science attendance roster, and must not have
-- that subject counted in their attendance denominator.
-- Core subjects do not need rows here - they come from class_subjects.

CREATE TABLE `student_subjects` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,
    `student_id`       BIGINT UNSIGNED NOT NULL,
    `subject_id`       INT UNSIGNED    NOT NULL,
    `is_elective`      TINYINT(1)      NOT NULL DEFAULT 1,
    `opted_on`         DATE            NULL,
    `dropped_on`       DATE            NULL,
    `is_active`        TINYINT(1)      NOT NULL DEFAULT 1,
    `created_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_student_subject` (`tenant_id`, `academic_year_id`, `student_id`, `subject_id`),
    KEY `idx_ss_subject` (`tenant_id`, `academic_year_id`, `subject_id`, `is_active`),
    CONSTRAINT `fk_ss_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ss_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ss_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/042_create_holidays.sql =====
-- 042_create_holidays.sql
-- TENANT SCOPE. Holidays are consulted BEFORE any attendance session is opened.
-- A date covered by a holiday cannot be marked unless an authorised admin
-- explicitly overrides it (brief section 23).
--
-- applies_to lets a school declare a holiday for one class only (e.g. Class 12
-- board-exam study leave) without closing the whole school.

CREATE TABLE `holidays` (
    `id`               INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,

    `name`             VARCHAR(120)    NOT NULL,
    `description`      VARCHAR(255)    NULL,
    `type`             ENUM('national','festival','school','vacation','weekend_override','custom')
                       NOT NULL DEFAULT 'school',

    `start_date`       DATE            NOT NULL,
    `end_date`         DATE            NOT NULL COMMENT 'Same as start_date for a single day',

    `applies_to`       ENUM('all','class','section','stream') NOT NULL DEFAULT 'all',
    `class_id`         INT UNSIGNED    NULL,
    `section_id`       INT UNSIGNED    NULL,
    `stream_id`        INT UNSIGNED    NULL,

    `is_working_day`   TINYINT(1)      NOT NULL DEFAULT 0
                       COMMENT '1 = this row RECLAIMS a normally-off day as working (e.g. a Saturday makeup class)',
    `counts_in_denominator` TINYINT(1) NOT NULL DEFAULT 0
                       COMMENT 'Almost always 0: a holiday must not depress attendance percentages',

    `created_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`       TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_holidays_uid` (`uid`),
    KEY `idx_holidays_tenant_range` (`tenant_id`, `start_date`, `end_date`, `deleted_at`)
        COMMENT 'The hot lookup: is DATE X a holiday for this school?',
    KEY `idx_holidays_year`  (`tenant_id`, `academic_year_id`),
    KEY `idx_holidays_class` (`tenant_id`, `class_id`, `section_id`),
    CONSTRAINT `fk_holidays_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_holidays_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_holidays_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_holidays_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `chk_holidays_dates` CHECK (`end_date` >= `start_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/043_create_working_day_rules.sql =====
-- 043_create_working_day_rules.sql
-- TENANT SCOPE. The weekly pattern: which weekdays a school actually operates.
-- One row per weekday per academic year.
--
-- WHY THIS TABLE EXISTS AT ALL:
-- Attendance percentage = present / working_days. Get the DENOMINATOR wrong and
-- every number a parent sees is wrong. A school running six days with alternate
-- Saturdays off cannot be represented by "weekends are Sat+Sun", so the pattern
-- is data, not a hard-coded assumption.
--
-- weekday uses ISO numbering: 1 = Monday ... 7 = Sunday.

CREATE TABLE `working_day_rules` (
    `id`               INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,
    `weekday`          TINYINT UNSIGNED NOT NULL COMMENT '1=Mon .. 7=Sun (ISO-8601)',

    `is_working`       TINYINT(1)      NOT NULL DEFAULT 1,
    `week_pattern`     ENUM('every','odd','even','1st','2nd','3rd','4th','last') NOT NULL DEFAULT 'every'
                       COMMENT 'Handles "2nd and 4th Saturday off" without a row per date',
    `day_type`         ENUM('full','half') NOT NULL DEFAULT 'full',
    `periods_count`    TINYINT UNSIGNED NULL COMMENT 'Expected teaching periods; used to flag unmarked sessions',

    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_working_day` (`tenant_id`, `academic_year_id`, `weekday`, `week_pattern`),
    KEY `idx_working_lookup` (`tenant_id`, `academic_year_id`, `is_working`),
    CONSTRAINT `fk_working_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `chk_weekday_range` CHECK (`weekday` BETWEEN 1 AND 7)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/044_create_leave_requests.sql =====
-- 044_create_leave_requests.sql
-- TENANT SCOPE. Covers student leave, faculty leave, and leave submitted by a
-- parent on behalf of a child (brief section 22).
--
-- POLYMORPHIC BY DESIGN: applicant_type + applicant_id points at either
-- `students` or `faculty`. MySQL cannot express a conditional foreign key, so
-- this ONE relationship is enforced in LeaveService rather than by InnoDB.
-- Documented deliberately - it is the only unguarded reference in the schema,
-- and it stays inside a tenant because tenant_id is still on the row and every
-- query is scoped.
--
-- Created BEFORE attendance_records, which links to it.

CREATE TABLE `leave_requests` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,

    `applicant_type`   ENUM('student','faculty') NOT NULL,
    `applicant_id`     BIGINT UNSIGNED NOT NULL COMMENT 'students.id or faculty.id - see note above',
    `submitted_by`     BIGINT UNSIGNED NOT NULL COMMENT 'users.id - may be a parent applying for a child',
    `on_behalf`        TINYINT(1)      NOT NULL DEFAULT 0,

    `leave_type`       ENUM('sick','casual','emergency','planned','medical','maternity','bereavement','other')
                       NOT NULL DEFAULT 'casual',
    `from_date`        DATE            NOT NULL,
    `to_date`          DATE            NOT NULL,
    `is_half_day`      TINYINT(1)      NOT NULL DEFAULT 0,
    `half_day_period`  ENUM('first','second') NULL,
    `total_days`       DECIMAL(4,1)    NOT NULL COMMENT 'Excludes holidays and non-working days',

    `reason`           TEXT            NOT NULL,
    `attachment_path`  VARCHAR(255)    NULL COMMENT 'Replaced by a file_storage FK in Group 4',

    `status`           ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    `decided_by`       BIGINT UNSIGNED NULL,
    `decided_at`       TIMESTAMP       NULL,
    `decision_note`    VARCHAR(500)    NULL,
    `cancelled_at`     TIMESTAMP       NULL,

    `affects_attendance` TINYINT(1)    NOT NULL DEFAULT 1
                       COMMENT '1 = approving this writes Leave into attendance_records for the range',

    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_leave_uid`       (`uid`),
    UNIQUE KEY `uq_leave_tenant_id` (`tenant_id`, `id`),
    KEY `idx_leave_applicant` (`tenant_id`, `applicant_type`, `applicant_id`, `from_date`),
    KEY `idx_leave_pending`   (`tenant_id`, `status`, `from_date`) COMMENT 'Approver inbox',
    KEY `idx_leave_range`     (`tenant_id`, `from_date`, `to_date`),
    CONSTRAINT `fk_leave_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_leave_submitter`
        FOREIGN KEY (`tenant_id`, `submitted_by`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_leave_dates` CHECK (`to_date` >= `from_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/045_create_leave_history.sql =====
-- 045_create_leave_history.sql
-- Append-only status trail. "Who approved this and when" must survive any
-- later edit to the leave request itself.

CREATE TABLE `leave_history` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `leave_request_id` BIGINT UNSIGNED NOT NULL,
    `action`           ENUM('submitted','approved','rejected','cancelled','edited','reopened') NOT NULL,
    `from_status`      VARCHAR(20)     NULL,
    `to_status`        VARCHAR(20)     NULL,
    `actor_id`         BIGINT UNSIGNED NULL COMMENT 'NULL = system',
    `note`             VARCHAR(500)    NULL,
    `ip_address`       VARBINARY(16)   NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    KEY `idx_leave_hist_request` (`tenant_id`, `leave_request_id`, `created_at`),
    CONSTRAINT `fk_leave_hist_request`
        FOREIGN KEY (`tenant_id`, `leave_request_id`) REFERENCES `leave_requests` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/046_create_attendance_sessions.sql =====
-- 046_create_attendance_sessions.sql
--
-- ============================================================================
-- ONE ROW PER MARKING EVENT, NOT PER STUDENT.
-- ============================================================================
-- A session is "Class 10-A, Physics, period 3, 21 August 2026". The 45 student
-- rows hang off it in attendance_records.
--
-- WHY THE SPLIT MATTERS:
--   1. DUPLICATE PREVENTION BECOMES A DATABASE GUARANTEE. Two teachers hitting
--      Submit at the same instant produce ONE session; the second insert fails
--      on uq_session_unique with error 1062 and is handled, not duplicated.
--      A flat "one row per student per day" table can only prevent this with
--      application-level checking, which races.
--   2. ATOMICITY. Marking a class = 1 session insert + 1 bulk record insert
--      inside one transaction. Either the whole class is marked or none of it.
--   3. METADATA LIVES ONCE. Who marked it, when, whether it is finalised or
--      locked - stored once, not repeated 45 times.
--
-- THE GENERATED COLUMNS:
--   subject_id is NULL for daily attendance; period_no is NULL when a school
--   does not use periods. MySQL treats every NULL as distinct, so a UNIQUE key
--   containing them would permit unlimited duplicates - exactly the bug we are
--   trying to make impossible. IFNULL(x, 0) turns "not applicable" into a real,
--   comparable value.

CREATE TABLE `attendance_sessions` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,

    `class_id`         INT UNSIGNED    NOT NULL,
    `section_id`       INT UNSIGNED    NOT NULL,
    `stream_id`        INT UNSIGNED    NULL,
    `subject_id`       INT UNSIGNED    NULL COMMENT 'NULL for daily attendance',

    `type`             ENUM('daily','subject') NOT NULL DEFAULT 'daily',
    `attendance_date`  DATE            NOT NULL,
    `period_no`        TINYINT UNSIGNED NULL,

    `subject_key`      INT UNSIGNED     GENERATED ALWAYS AS (IFNULL(`subject_id`, 0)) STORED,
    `period_key`       TINYINT UNSIGNED GENERATED ALWAYS AS (IFNULL(`period_no`, 0))  STORED,

    `total_students`   SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Roster size AT MARKING TIME',
    `present_count`    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `absent_count`     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `leave_count`      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `late_count`       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `half_day_count`   SMALLINT UNSIGNED NOT NULL DEFAULT 0,

    `status`           ENUM('draft','final','corrected','void') NOT NULL DEFAULT 'draft',
    `marked_by`        BIGINT UNSIGNED NOT NULL COMMENT 'users.id',
    `marked_at`        TIMESTAMP       NULL,
    `finalized_at`     TIMESTAMP       NULL,
    `locked_at`        TIMESTAMP       NULL COMMENT 'After this, only a correction with permission can change records',

    `is_holiday_override` TINYINT(1)   NOT NULL DEFAULT 0
                       COMMENT 'Set when an admin deliberately marks on a holiday',
    `override_reason`  VARCHAR(255)    NULL,
    `remarks`          VARCHAR(500)    NULL,

    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sessions_uid`       (`uid`),
    UNIQUE KEY `uq_sessions_tenant_id` (`tenant_id`, `id`),
    -- The constraint that makes duplicate attendance impossible:
    UNIQUE KEY `uq_session_unique`
        (`tenant_id`, `class_id`, `section_id`, `subject_key`, `attendance_date`, `period_key`),

    KEY `idx_sessions_tenant_date`   (`tenant_id`, `attendance_date`, `status`),
    KEY `idx_sessions_class_date`    (`tenant_id`, `class_id`, `section_id`, `attendance_date`),
    KEY `idx_sessions_marker`        (`tenant_id`, `marked_by`, `attendance_date`),
    KEY `idx_sessions_year_pending`  (`tenant_id`, `academic_year_id`, `status`, `attendance_date`),

    CONSTRAINT `fk_sessions_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sessions_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sessions_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sessions_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sessions_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_sessions_marker`
        FOREIGN KEY (`tenant_id`, `marked_by`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/047_create_attendance_records.sql =====
-- 047_create_attendance_records.sql
--
-- THE LARGEST TABLE IN THE SYSTEM.
-- Rough sizing: 1,200 students x 200 school days x 6 periods = ~1.4M rows per
-- school per year. Index choices here decide whether reports take 200ms or 40s.
--
-- attendance_date and subject_id are DENORMALISED from the session. This is a
-- deliberate exception to normalisation: without them, every "student X in
-- April" query needs a join to sessions before it can filter by date, which
-- kills index usage on the biggest table in the database. They are written once
-- by the same transaction that creates the session and never change.
--
-- STATUSES (brief section 17): Present, Absent, Leave, Half Day, Late, Holiday.
-- Holiday appears here only for override sessions; normally a holiday means no
-- session exists at all.

CREATE TABLE `attendance_records` (
    `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`               CHAR(26)        NOT NULL,
    `tenant_id`         BIGINT UNSIGNED NOT NULL,
    `session_id`        BIGINT UNSIGNED NOT NULL,
    `student_id`        BIGINT UNSIGNED NOT NULL,

    `attendance_date`   DATE            NOT NULL COMMENT 'Denormalised from session - see note',
    `subject_id`        INT UNSIGNED    NULL     COMMENT 'Denormalised from session',
    `subject_key`       INT UNSIGNED    GENERATED ALWAYS AS (IFNULL(`subject_id`, 0)) STORED,

    `status`            ENUM('present','absent','leave','half_day','late','holiday') NOT NULL,
    `minutes_late`      SMALLINT UNSIGNED NULL,
    `half_day_period`   ENUM('first','second') NULL,

    `weight`            DECIMAL(3,2)    NOT NULL DEFAULT 1.00
                        COMMENT 'Credit toward the numerator: present=1.00, half_day=0.50, late=configurable, absent=0.00',
    `counts_in_total`   TINYINT(1)      NOT NULL DEFAULT 1
                        COMMENT '0 excludes the row from the DENOMINATOR (e.g. approved medical leave, if the school configures it so)',

    `leave_request_id`  BIGINT UNSIGNED NULL COMMENT 'Set when this row was produced by an approved leave. FK is RESTRICT, not SET NULL: a composite FK cannot null tenant_id (MySQL 1830), and leave is never hard-deleted anyway',
    `remarks`           VARCHAR(255)    NULL,

    `marked_by`         BIGINT UNSIGNED NOT NULL,
    `marked_at`         TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_corrected`      TINYINT(1)      NOT NULL DEFAULT 0,
    `corrected_by`      BIGINT UNSIGNED NULL,
    `corrected_at`      TIMESTAMP       NULL,

    `created_at`        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_records_uid`       (`uid`),
    UNIQUE KEY `uq_records_tenant_id` (`tenant_id`, `id`),
    -- One row per student per session. The session key already guarantees one
    -- session per class/subject/date/period, so together these make a duplicate
    -- attendance mark structurally impossible.
    UNIQUE KEY `uq_record_session_student` (`tenant_id`, `session_id`, `student_id`),

    KEY `idx_records_student_date` (`tenant_id`, `student_id`, `attendance_date`, `status`)
        COMMENT 'Student attendance history and percentage - the hottest report query',
    KEY `idx_records_subject_student` (`tenant_id`, `subject_key`, `student_id`, `attendance_date`)
        COMMENT 'Subject-wise percentage',
    KEY `idx_records_date_status`  (`tenant_id`, `attendance_date`, `status`)
        COMMENT 'Whole-school daily dashboard',
    KEY `idx_records_session`      (`tenant_id`, `session_id`),
    KEY `idx_records_leave`        (`tenant_id`, `leave_request_id`),

    CONSTRAINT `fk_records_session`
        FOREIGN KEY (`tenant_id`, `session_id`) REFERENCES `attendance_sessions` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_records_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_records_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_records_leave`
        FOREIGN KEY (`tenant_id`, `leave_request_id`) REFERENCES `leave_requests` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_records_marker`
        FOREIGN KEY (`tenant_id`, `marked_by`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/048_create_attendance_corrections.sql =====
-- 048_create_attendance_corrections.sql
-- APPEND-ONLY. The original value is never silently overwritten.
--
-- Attendance is the record a parent may dispute months later ("my child was
-- present on 14 March"). Without this table you cannot answer who changed it,
-- when, or why - and an unexplained change is worse than no system at all.

CREATE TABLE `attendance_corrections` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`            CHAR(26)        NOT NULL,
    `tenant_id`      BIGINT UNSIGNED NOT NULL,
    `record_id`      BIGINT UNSIGNED NOT NULL,
    `session_id`     BIGINT UNSIGNED NOT NULL,
    `student_id`     BIGINT UNSIGNED NOT NULL,

    `old_status`     ENUM('present','absent','leave','half_day','late','holiday') NOT NULL,
    `new_status`     ENUM('present','absent','leave','half_day','late','holiday') NOT NULL,
    `old_minutes_late` SMALLINT UNSIGNED NULL,
    `new_minutes_late` SMALLINT UNSIGNED NULL,

    `reason`         VARCHAR(500)    NOT NULL COMMENT 'Mandatory - a correction without a reason is not accepted',
    `corrected_by`   BIGINT UNSIGNED NOT NULL,
    `approved_by`    BIGINT UNSIGNED NULL COMMENT 'For schools requiring admin approval of faculty corrections',
    `days_after_event` SMALLINT UNSIGNED NULL COMMENT 'How late the correction was; surfaces suspicious patterns',

    `ip_address`     VARBINARY(16)   NULL,
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_corrections_uid` (`uid`),
    KEY `idx_corr_record`  (`tenant_id`, `record_id`, `created_at`),
    KEY `idx_corr_student` (`tenant_id`, `student_id`, `created_at`),
    KEY `idx_corr_actor`   (`tenant_id`, `corrected_by`, `created_at`)
        COMMENT 'Audit view: which teacher corrects most often?',
    CONSTRAINT `fk_corr_record`
        FOREIGN KEY (`tenant_id`, `record_id`) REFERENCES `attendance_records` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_corr_session`
        FOREIGN KEY (`tenant_id`, `session_id`) REFERENCES `attendance_sessions` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_corr_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_corr_actor`
        FOREIGN KEY (`tenant_id`, `corrected_by`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/049_create_attendance_summaries.sql =====
-- 049_create_attendance_summaries.sql
--
-- A REBUILDABLE CACHE, NOT A SOURCE OF TRUTH.
-- Built nightly by `attendance:build-summaries` from attendance_records.
--
-- THE RULE (brief section 18: avoid redundant calculated values):
--   Dashboards and list screens read THIS table.
--   Reports, certificates, and anything a parent sees are computed LIVE from
--   attendance_records.
-- If this table is ever wrong, TRUNCATE and rebuild - nothing depends on it
-- that cannot be recomputed.
--
-- period_month is stored as an INT (202608) rather than a DATE so the unique
-- key stays narrow and range scans by month are trivial.

CREATE TABLE `attendance_summaries` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `student_id`       BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,
    `subject_id`       INT UNSIGNED    NULL COMMENT 'NULL = overall daily attendance',
    `subject_key`      INT UNSIGNED    GENERATED ALWAYS AS (IFNULL(`subject_id`, 0)) STORED,
    `period_month`     MEDIUMINT UNSIGNED NOT NULL COMMENT 'YYYYMM, e.g. 202608',

    `working_days`     SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'The DENOMINATOR',
    `present_count`    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `absent_count`     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `leave_count`      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `half_day_count`   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `late_count`       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `weighted_present` DECIMAL(6,2)    NOT NULL DEFAULT 0.00 COMMENT 'Sum of records.weight - the NUMERATOR',
    `percentage`       DECIMAL(5,2)    NOT NULL DEFAULT 0.00,

    `computed_at`      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `source_row_count` INT UNSIGNED    NOT NULL DEFAULT 0 COMMENT 'Rows aggregated; drift detection',

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_summary`
        (`tenant_id`, `student_id`, `academic_year_id`, `subject_key`, `period_month`),
    KEY `idx_summary_year`      (`tenant_id`, `academic_year_id`, `period_month`),
    KEY `idx_summary_defaulter` (`tenant_id`, `academic_year_id`, `percentage`)
        COMMENT 'Students below the attendance threshold',
    CONSTRAINT `fk_summary_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_summary_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_summary_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/050_create_timetable_periods.sql =====
-- 050_create_timetable_periods.sql
-- The bell schedule. Shared by the timetable (Group 4) and by subject-wise
-- attendance, which records period_no.
-- Breaks are rows too (is_break = 1) so the printed timetable renders correctly.

CREATE TABLE `timetable_periods` (
    `id`               INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,

    `period_no`        TINYINT UNSIGNED NOT NULL,
    `name`             VARCHAR(50)     NOT NULL COMMENT 'Period 1, Lunch Break, Assembly',
    `start_time`       TIME            NOT NULL,
    `end_time`         TIME            NOT NULL,
    `is_break`         TINYINT(1)      NOT NULL DEFAULT 0,
    `applies_to_class_id` INT UNSIGNED NULL COMMENT 'NULL = all classes; set when senior classes run a different schedule',
    `display_order`    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1)      NOT NULL DEFAULT 1,

    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_periods_uid`       (`uid`),
    UNIQUE KEY `uq_periods_tenant_id` (`tenant_id`, `id`),
    UNIQUE KEY `uq_period_no` (`tenant_id`, `academic_year_id`, `period_no`, `applies_to_class_id`),
    KEY `idx_periods_lookup` (`tenant_id`, `academic_year_id`, `is_active`, `display_order`),
    CONSTRAINT `fk_periods_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_periods_class`
        FOREIGN KEY (`tenant_id`, `applies_to_class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `chk_period_times` CHECK (`end_time` > `start_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/051_create_file_storage.sql =====
-- 051_create_file_storage.sql
-- TENANT SCOPE. The single registry for every uploaded file in the system.
-- Created FIRST in this group because attachments, materials, documents,
-- imports and reports all reference it.
--
-- SECURITY MODEL (brief sections 19 and 40):
--   * stored_name is a ULID + canonical extension. The user's filename is kept
--     in original_name for display ONLY and is never used on disk - that is
--     what kills path traversal and double-extension attacks at the source.
--   * storage_path is relative to the disk root, never absolute, so moving to
--     S3 later does not require rewriting rows.
--   * NO file is reachable by URL. Downloads go through an authenticated
--     controller that re-checks tenant + policy on every request.
--   * checksum_sha256 detects corruption and de-duplicates identical uploads.

CREATE TABLE `file_storage` (
    `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`             CHAR(26)        NOT NULL COMMENT 'The ONLY identifier ever exposed to a client',
    `tenant_id`       BIGINT UNSIGNED NOT NULL,
    `uploaded_by`     BIGINT UNSIGNED NOT NULL,

    `original_name`   VARCHAR(255)    NOT NULL COMMENT 'Display only - NEVER used to build a path',
    `stored_name`     VARCHAR(120)    NOT NULL COMMENT 'ULID + extension',
    `extension`       VARCHAR(10)     NOT NULL,
    `mime_type`       VARCHAR(120)    NOT NULL COMMENT 'From finfo content sniffing, not the client header',
    `file_size`       BIGINT UNSIGNED NOT NULL COMMENT 'Bytes; summed for the storage quota',
    `checksum_sha256` CHAR(64)        NOT NULL,

    `disk`            VARCHAR(20)     NOT NULL DEFAULT 'local' COMMENT 'local | s3 | r2 - enables gradual migration',
    `storage_path`    VARCHAR(255)    NOT NULL COMMENT 'Relative to the disk root',
    `visibility`      ENUM('private','tenant_public') NOT NULL DEFAULT 'private',

    `entity_type`     VARCHAR(40)     NULL COMMENT 'assignment | study_material | student_document | branding | import | report',
    `entity_id`       BIGINT UNSIGNED NULL,

    `download_count`  INT UNSIGNED    NOT NULL DEFAULT 0,
    `last_accessed_at` TIMESTAMP      NULL,
    `scan_status`     ENUM('pending','clean','rejected','skipped') NOT NULL DEFAULT 'skipped'
                      COMMENT 'Reserved for AV scanning; skipped on shared hosting',

    `unlinked_at`     TIMESTAMP       NULL COMMENT 'Owning record deleted; physical file removed by cron after a 7-day grace window',
    `created_at`      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`      TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_files_uid`         (`uid`),
    UNIQUE KEY `uq_files_tenant_id`   (`tenant_id`, `id`),
    UNIQUE KEY `uq_files_stored_name` (`stored_name`),
    KEY `idx_files_entity`      (`tenant_id`, `entity_type`, `entity_id`),
    KEY `idx_files_quota`       (`tenant_id`, `deleted_at`, `file_size`) COMMENT 'Storage quota sum',
    KEY `idx_files_uploader`    (`tenant_id`, `uploaded_by`, `created_at`),
    KEY `idx_files_orphan_scan` (`unlinked_at`),
    KEY `idx_files_checksum`    (`tenant_id`, `checksum_sha256`),
    CONSTRAINT `fk_files_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_files_uploader`
        FOREIGN KEY (`tenant_id`, `uploaded_by`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/052_create_student_documents.sql =====
-- 052_create_student_documents.sql
-- Deferred from Group 2 until file_storage existed.
-- Birth certificates, transfer certificates, photos, medical records - the most
-- sensitive PII in the system. Access is restricted to school admins and the
-- student's own linked guardians, enforced in FileAccessPolicy.

CREATE TABLE `student_documents` (
    `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`          CHAR(26)        NOT NULL,
    `tenant_id`    BIGINT UNSIGNED NOT NULL,
    `student_id`   BIGINT UNSIGNED NOT NULL,
    `file_id`      BIGINT UNSIGNED NOT NULL,

    `type`         ENUM('photo','birth_certificate','transfer_certificate','aadhaar','address_proof',
                        'medical','previous_marksheet','caste_certificate','other') NOT NULL,
    `title`        VARCHAR(150)    NOT NULL,
    `notes`        VARCHAR(255)    NULL,
    `is_verified`  TINYINT(1)      NOT NULL DEFAULT 0,
    `verified_by`  BIGINT UNSIGNED NULL,
    `verified_at`  TIMESTAMP       NULL,
    `expires_at`   DATE            NULL,

    `uploaded_by`  BIGINT UNSIGNED NOT NULL,
    `created_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`   TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_student_docs_uid` (`uid`),
    KEY `idx_student_docs` (`tenant_id`, `student_id`, `type`, `deleted_at`),
    KEY `idx_student_docs_file` (`tenant_id`, `file_id`),
    CONSTRAINT `fk_student_docs_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_student_docs_file`
        FOREIGN KEY (`tenant_id`, `file_id`) REFERENCES `file_storage` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/053_create_timetables.sql =====
-- 053_create_timetables.sql
-- One timetable per class+section per academic year, with an effective date
-- range so a mid-year revision does not destroy the old one.
-- Only ONE published timetable may be effective on any given date - enforced in
-- TimetableService, since MySQL has no exclusion constraints.

CREATE TABLE `timetables` (
    `id`               INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,
    `class_id`         INT UNSIGNED    NOT NULL,
    `section_id`       INT UNSIGNED    NOT NULL,
    `stream_id`        INT UNSIGNED    NULL,

    `name`             VARCHAR(120)    NOT NULL COMMENT 'Term 1 Timetable',
    `effective_from`   DATE            NOT NULL,
    `effective_to`     DATE            NULL COMMENT 'NULL = until end of year',
    `status`           ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
    `published_at`     TIMESTAMP       NULL,
    `published_by`     BIGINT UNSIGNED NULL,
    `notes`            VARCHAR(255)    NULL,

    `created_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`       TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_timetables_uid`       (`uid`),
    UNIQUE KEY `uq_timetables_tenant_id` (`tenant_id`, `id`),
    KEY `idx_tt_lookup` (`tenant_id`, `academic_year_id`, `class_id`, `section_id`, `status`),
    KEY `idx_tt_effective` (`tenant_id`, `effective_from`, `effective_to`),
    CONSTRAINT `fk_tt_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_tt_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_tt_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_tt_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_tt_dates` CHECK (`effective_to` IS NULL OR `effective_to` >= `effective_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/054_create_timetable_slots.sql =====
-- 054_create_timetable_slots.sql
-- One row per weekday per period per timetable.
--
-- CONFLICT DETECTION (brief section 21) is what these indexes are for:
--   * idx_slot_faculty_conflict - is this teacher already booked at this
--     weekday+period anywhere in the school?
--   * idx_slot_room_conflict    - is this room already booked?
-- Both checks run BEFORE insert in ConflictDetector. They cannot be unique
-- constraints because a conflict spans MULTIPLE timetables (different sections),
-- and the academic_year_id needed to scope them is denormalised here for exactly
-- that reason.

CREATE TABLE `timetable_slots` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `timetable_id`     INT UNSIGNED    NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL COMMENT 'Denormalised - needed to scope conflict lookups',

    `weekday`          TINYINT UNSIGNED NOT NULL COMMENT '1=Mon .. 7=Sun (ISO-8601)',
    `period_id`        INT UNSIGNED    NOT NULL,
    `subject_id`       INT UNSIGNED    NULL COMMENT 'NULL for free periods and breaks',
    `faculty_id`       BIGINT UNSIGNED NULL,
    `room_id`          INT UNSIGNED    NULL,
    `slot_type`        ENUM('class','lab','break','free','activity','assembly') NOT NULL DEFAULT 'class',
    `notes`            VARCHAR(191)    NULL,

    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_slots_uid` (`uid`),
    UNIQUE KEY `uq_slot_unique` (`tenant_id`, `timetable_id`, `weekday`, `period_id`)
        COMMENT 'A section cannot have two subjects in one period',
    KEY `idx_slot_faculty_conflict` (`tenant_id`, `academic_year_id`, `faculty_id`, `weekday`, `period_id`),
    KEY `idx_slot_room_conflict`    (`tenant_id`, `academic_year_id`, `room_id`, `weekday`, `period_id`),
    KEY `idx_slot_timetable`        (`tenant_id`, `timetable_id`, `weekday`),
    CONSTRAINT `fk_slots_timetable`
        FOREIGN KEY (`tenant_id`, `timetable_id`) REFERENCES `timetables` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_slots_period`
        FOREIGN KEY (`tenant_id`, `period_id`) REFERENCES `timetable_periods` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_slots_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_slots_faculty`
        FOREIGN KEY (`tenant_id`, `faculty_id`) REFERENCES `faculty` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_slots_room`
        FOREIGN KEY (`tenant_id`, `room_id`) REFERENCES `rooms` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_slot_weekday` CHECK (`weekday` BETWEEN 1 AND 7)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/055_create_assignments.sql =====
-- 055_create_assignments.sql
-- Faculty create; students and parents read (brief section 20).
-- section_id NULL = the assignment applies to every section of the class.

CREATE TABLE `assignments` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,

    `class_id`         INT UNSIGNED    NOT NULL,
    `section_id`       INT UNSIGNED    NULL COMMENT 'NULL = all sections of the class',
    `stream_id`        INT UNSIGNED    NULL,
    `subject_id`       INT UNSIGNED    NOT NULL,
    `faculty_id`       BIGINT UNSIGNED NOT NULL,

    `title`            VARCHAR(200)    NOT NULL,
    `description`      TEXT            NULL,
    `instructions`     TEXT            NULL,
    `assigned_date`    DATE            NOT NULL,
    `due_date`         DATETIME        NOT NULL,
    `max_marks`        SMALLINT UNSIGNED NULL,
    `allow_submission` TINYINT(1)      NOT NULL DEFAULT 0 COMMENT 'Online submission is optional per assignment',
    `allow_late`       TINYINT(1)      NOT NULL DEFAULT 1,

    `status`           ENUM('draft','published','closed','archived') NOT NULL DEFAULT 'draft',
    `published_at`     TIMESTAMP       NULL,
    `notified_at`      TIMESTAMP       NULL COMMENT 'Guard against re-notifying on every edit',

    `created_by`       BIGINT UNSIGNED NOT NULL,
    `updated_by`       BIGINT UNSIGNED NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`       TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_assignments_uid`       (`uid`),
    UNIQUE KEY `uq_assignments_tenant_id` (`tenant_id`, `id`),
    KEY `idx_assign_target` (`tenant_id`, `class_id`, `section_id`, `subject_id`, `due_date`),
    KEY `idx_assign_due`    (`tenant_id`, `status`, `due_date`) COMMENT 'Due-tomorrow reminder cron',
    KEY `idx_assign_faculty`(`tenant_id`, `faculty_id`, `created_at`),
    CONSTRAINT `fk_assign_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_assign_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_assign_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_assign_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_assign_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_assign_faculty`
        FOREIGN KEY (`tenant_id`, `faculty_id`) REFERENCES `faculty` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/056_create_assignment_attachments.sql =====
-- 056_create_assignment_attachments.sql
-- Join table to file_storage. RESTRICT on the file side: files are unlinked
-- first, then removed by the cleanup cron, never yanked out from under a row.

CREATE TABLE `assignment_attachments` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`     BIGINT UNSIGNED NOT NULL,
    `assignment_id` BIGINT UNSIGNED NOT NULL,
    `file_id`       BIGINT UNSIGNED NOT NULL,
    `display_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_assign_attachment` (`tenant_id`, `assignment_id`, `file_id`),
    KEY `idx_assign_att_file` (`tenant_id`, `file_id`),
    CONSTRAINT `fk_assign_att_assignment`
        FOREIGN KEY (`tenant_id`, `assignment_id`) REFERENCES `assignments` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_assign_att_file`
        FOREIGN KEY (`tenant_id`, `file_id`) REFERENCES `file_storage` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/057_create_assignment_submissions.sql =====
-- 057_create_assignment_submissions.sql
-- OPTIONAL FEATURE (brief section 20 lists it as Phase 7+). The table ships now
-- so the schema is stable; the UI can arrive later without a migration.

CREATE TABLE `assignment_submissions` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`           CHAR(26)        NOT NULL,
    `tenant_id`     BIGINT UNSIGNED NOT NULL,
    `assignment_id` BIGINT UNSIGNED NOT NULL,
    `student_id`    BIGINT UNSIGNED NOT NULL,
    `file_id`       BIGINT UNSIGNED NULL,

    `content`       TEXT            NULL COMMENT 'Typed answer, when no file is attached',
    `submitted_at`  TIMESTAMP       NULL,
    `is_late`       TINYINT(1)      NOT NULL DEFAULT 0,
    `status`        ENUM('pending','submitted','late','graded','returned') NOT NULL DEFAULT 'pending',

    `marks`         DECIMAL(6,2)    NULL,
    `feedback`      TEXT            NULL,
    `graded_by`     BIGINT UNSIGNED NULL,
    `graded_at`     TIMESTAMP       NULL,

    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_submissions_uid` (`uid`),
    UNIQUE KEY `uq_submission`      (`tenant_id`, `assignment_id`, `student_id`),
    KEY `idx_submission_student` (`tenant_id`, `student_id`, `status`),
    KEY `idx_submission_grading` (`tenant_id`, `assignment_id`, `status`),
    CONSTRAINT `fk_submission_assignment`
        FOREIGN KEY (`tenant_id`, `assignment_id`) REFERENCES `assignments` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_submission_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_submission_file`
        FOREIGN KEY (`tenant_id`, `file_id`) REFERENCES `file_storage` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/058_create_study_materials.sql =====
-- 058_create_study_materials.sql
-- PDFs, notes, slides, images, archives and video LINKS (brief section 19).
--
-- Video links are stored as text and rendered client-side. They are never
-- fetched server-side - that would open an SSRF hole, and there is no reason
-- for the server to retrieve a YouTube URL.

CREATE TABLE `study_materials` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,

    `class_id`         INT UNSIGNED    NOT NULL,
    `section_id`       INT UNSIGNED    NULL COMMENT 'NULL = all sections',
    `stream_id`        INT UNSIGNED    NULL,
    `subject_id`       INT UNSIGNED    NULL,
    `faculty_id`       BIGINT UNSIGNED NOT NULL,

    `title`            VARCHAR(200)    NOT NULL,
    `description`      TEXT            NULL,
    `type`             ENUM('file','link','video') NOT NULL DEFAULT 'file',
    `external_url`     VARCHAR(500)    NULL COMMENT 'Rendered client-side only; never fetched by the server',
    `chapter`          VARCHAR(120)    NULL,

    `is_published`     TINYINT(1)      NOT NULL DEFAULT 1,
    `available_from`   DATE            NULL,
    `available_until`  DATE            NULL,
    `download_count`   INT UNSIGNED    NOT NULL DEFAULT 0,

    `created_by`       BIGINT UNSIGNED NOT NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`       TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_materials_uid`       (`uid`),
    UNIQUE KEY `uq_materials_tenant_id` (`tenant_id`, `id`),
    KEY `idx_material_target` (`tenant_id`, `class_id`, `section_id`, `subject_id`, `created_at`),
    KEY `idx_material_faculty`(`tenant_id`, `faculty_id`, `created_at`),
    CONSTRAINT `fk_material_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_material_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_material_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_material_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_material_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_material_faculty`
        FOREIGN KEY (`tenant_id`, `faculty_id`) REFERENCES `faculty` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/059_create_study_material_files.sql =====
-- 059_create_study_material_files.sql

CREATE TABLE `study_material_files` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`     BIGINT UNSIGNED NOT NULL,
    `material_id`   BIGINT UNSIGNED NOT NULL,
    `file_id`       BIGINT UNSIGNED NOT NULL,
    `display_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_material_file` (`tenant_id`, `material_id`, `file_id`),
    KEY `idx_material_files_file` (`tenant_id`, `file_id`),
    CONSTRAINT `fk_material_files_material`
        FOREIGN KEY (`tenant_id`, `material_id`) REFERENCES `study_materials` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_material_files_file`
        FOREIGN KEY (`tenant_id`, `file_id`) REFERENCES `file_storage` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/060_create_announcements.sql =====
-- 060_create_announcements.sql
-- DUAL SCOPE: tenant_id NULL = a PLATFORM announcement written by the Super
-- Admin and visible to every school. tenant_id set = a school announcement.
--
-- Because tenant_id is nullable here, announcement_reads uses a SINGLE-column
-- FK to announcements(id) rather than the composite pattern - a composite FK
-- cannot match a NULL parent tenant_id. Scoping is enforced in the repository,
-- which is the one place in the content schema where that is true.

CREATE TABLE `announcements` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`            CHAR(26)        NOT NULL,
    `tenant_id`      BIGINT UNSIGNED NULL COMMENT 'NULL = platform-wide announcement',

    `title`          VARCHAR(200)    NOT NULL,
    `content`        TEXT            NOT NULL,
    `excerpt`        VARCHAR(300)    NULL,
    `priority`       ENUM('normal','important','urgent') NOT NULL DEFAULT 'normal',

    `audience`       JSON            NOT NULL
                     COMMENT '{"roles":["student","parent"],"classes":[3,4],"sections":[]} - empty arrays mean "all"',
    `audience_type`  ENUM('all','role','class','section','custom') NOT NULL DEFAULT 'all',

    `publish_at`     TIMESTAMP       NULL,
    `expires_at`     TIMESTAMP       NULL,
    `status`         ENUM('draft','scheduled','published','expired','archived') NOT NULL DEFAULT 'draft',

    `attachment_id`  BIGINT UNSIGNED NULL,
    `is_pinned`      TINYINT(1)      NOT NULL DEFAULT 0,
    `notify_email`   TINYINT(1)      NOT NULL DEFAULT 0,
    `notified_at`    TIMESTAMP       NULL,
    `view_count`     INT UNSIGNED    NOT NULL DEFAULT 0,

    `created_by`     BIGINT UNSIGNED NOT NULL,
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`     TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_announcements_uid` (`uid`),
    KEY `idx_ann_tenant_publish` (`tenant_id`, `status`, `publish_at`, `expires_at`),
    KEY `idx_ann_scheduler`      (`status`, `publish_at`) COMMENT 'Cron publishes scheduled rows',
    KEY `idx_ann_creator`        (`created_by`),
    CONSTRAINT `fk_ann_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/061_create_announcement_reads.sql =====
-- 061_create_announcement_reads.sql
-- Read receipts. Single-column FK to announcements for the reason explained in
-- migration 060 (nullable parent tenant_id).

CREATE TABLE `announcement_reads` (
    `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`       BIGINT UNSIGNED NULL,
    `announcement_id` BIGINT UNSIGNED NOT NULL,
    `user_id`         BIGINT UNSIGNED NOT NULL,
    `read_at`         TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_announcement_read` (`announcement_id`, `user_id`),
    KEY `idx_ann_reads_user` (`user_id`, `read_at`),
    CONSTRAINT `fk_ann_reads_announcement`
        FOREIGN KEY (`announcement_id`) REFERENCES `announcements` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ann_reads_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/062_create_notification_templates.sql =====
-- 062_create_notification_templates.sql
-- PLATFORM SCOPE. Reusable bodies with {{placeholders}}. A school may override
-- the subject line via tenant_settings; the template itself stays global so a
-- security-relevant mail (password reset) cannot be edited by a tenant.

CREATE TABLE `notification_templates` (
    `id`             SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `key_name`       VARCHAR(80)  NOT NULL COMMENT 'student.absent, leave.approved, subscription.expiring',
    `name`           VARCHAR(150) NOT NULL,
    `channel`        ENUM('database','mail','sms','all') NOT NULL DEFAULT 'all',
    `subject`        VARCHAR(200) NULL,
    `body_html`      TEXT         NULL,
    `body_text`      TEXT         NULL,
    `placeholders`   JSON         NULL COMMENT 'Documented variable list for the editor UI',
    `is_active`      TINYINT(1)   NOT NULL DEFAULT 1,
    `is_system`      TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'System templates cannot be disabled',
    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_template_key` (`key_name`, `channel`),
    KEY `idx_templates_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/063_create_notifications.sql =====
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

-- ===== migrations/064_create_notification_preferences.sql =====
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

-- ===== migrations/065_create_email_queue.sql =====
-- 065_create_email_queue.sql
-- Drained every minute by cron using SELECT ... FOR UPDATE SKIP LOCKED, so
-- overlapping runs never double-send.
--
-- Recipient ADDRESSES are stored, not user_id foreign keys. A queued mail must
-- still be deliverable if the user row is deleted between queueing and sending,
-- and a failed delivery must not cascade into the identity tables.

CREATE TABLE `email_queue` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`            CHAR(26)        NOT NULL,
    `tenant_id`      BIGINT UNSIGNED NULL,

    `to_email`       VARCHAR(191)    NOT NULL,
    `to_name`        VARCHAR(150)    NULL,
    `cc`             VARCHAR(500)    NULL,
    `bcc`            VARCHAR(500)    NULL,
    `reply_to`       VARCHAR(191)    NULL,

    `subject`        VARCHAR(255)    NOT NULL,
    `body_html`      MEDIUMTEXT      NULL,
    `body_text`      MEDIUMTEXT      NULL,
    `template_key`   VARCHAR(80)     NULL,
    `payload`        JSON            NULL,
    `attachments`    JSON            NULL COMMENT 'file_storage uids, resolved at send time',

    `priority`       TINYINT UNSIGNED NOT NULL DEFAULT 5 COMMENT '1 = highest',
    `status`         ENUM('pending','reserved','sent','failed','cancelled') NOT NULL DEFAULT 'pending',
    `attempts`       TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts`   TINYINT UNSIGNED NOT NULL DEFAULT 5,
    `scheduled_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `reserved_at`    TIMESTAMP       NULL,
    `sent_at`        TIMESTAMP       NULL,
    `last_error`     VARCHAR(500)    NULL,
    `message_id`     VARCHAR(191)    NULL COMMENT 'SMTP message id for bounce correlation',

    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_email_queue_uid` (`uid`),
    KEY `idx_email_pending` (`status`, `scheduled_at`, `priority`, `id`) COMMENT 'The worker claim query',
    KEY `idx_email_tenant`  (`tenant_id`, `created_at`),
    KEY `idx_email_stuck`   (`status`, `reserved_at`) COMMENT 'Reclaim rows reserved by a crashed run'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/066_create_sms_queue.sql =====
-- 066_create_sms_queue.sql
-- Same shape as email_queue. DISABLED by default in v1 (feature_sms is a plan
-- limit). The table ships now so enabling SMS later needs no migration.

CREATE TABLE `sms_queue` (
    `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`          CHAR(26)        NOT NULL,
    `tenant_id`    BIGINT UNSIGNED NULL,

    `to_phone`     VARCHAR(20)     NOT NULL,
    `message`      VARCHAR(1000)   NOT NULL,
    `template_key` VARCHAR(80)     NULL,
    `dlt_template_id` VARCHAR(40)  NULL COMMENT 'Indian TRAI DLT registration id',
    `provider`     VARCHAR(30)     NULL,
    `segments`     TINYINT UNSIGNED NOT NULL DEFAULT 1,

    `status`       ENUM('pending','reserved','sent','failed','cancelled') NOT NULL DEFAULT 'pending',
    `attempts`     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `scheduled_at` TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `reserved_at`  TIMESTAMP       NULL,
    `sent_at`      TIMESTAMP       NULL,
    `provider_message_id` VARCHAR(120) NULL,
    `last_error`   VARCHAR(500)    NULL,

    `created_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sms_queue_uid` (`uid`),
    KEY `idx_sms_pending` (`status`, `scheduled_at`, `id`),
    KEY `idx_sms_tenant`  (`tenant_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/067_create_audit_logs.sql =====
-- 067_create_audit_logs.sql
--
-- APPEND-ONLY BY DATABASE PRIVILEGE, NOT BY CONVENTION.
-- The application MySQL user is granted INSERT and SELECT on this table only -
-- no UPDATE, no DELETE. An attacker who reaches the application cannot erase
-- their own trail. Archival runs under the separate migration user.
--
-- No FK to users: a deleted user must not take their audit trail with them.
-- actor_email is denormalised for the same reason - the log must remain
-- readable after the account is gone.

CREATE TABLE `audit_logs` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`            CHAR(26)        NOT NULL,
    `tenant_id`      BIGINT UNSIGNED NULL,
    `user_id`        BIGINT UNSIGNED NULL,
    `actor_email`    VARCHAR(191)    NULL COMMENT 'Denormalised - survives user deletion',
    `actor_role`     VARCHAR(40)     NULL,
    `impersonator_id` BIGINT UNSIGNED NULL COMMENT 'Set when a Super Admin acted as another user',

    `action`         VARCHAR(80)     NOT NULL COMMENT 'student.created, attendance.corrected, subscription.suspended',
    `entity_type`    VARCHAR(60)     NULL,
    `entity_id`      BIGINT UNSIGNED NULL,
    `entity_uid`     CHAR(26)        NULL,
    `description`    VARCHAR(500)    NULL,

    `old_values`     JSON            NULL COMMENT 'Sensitive fields redacted before storage',
    `new_values`     JSON            NULL,

    `severity`       ENUM('info','notice','warning','critical') NOT NULL DEFAULT 'info'
                     COMMENT 'critical is reserved for tenant-isolation violations and privilege changes',
    `ip_address`     VARBINARY(16)   NULL,
    `user_agent`     VARCHAR(255)    NULL,
    `request_id`     CHAR(26)        NULL COMMENT 'Correlates with api_logs and the application log',
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_audit_uid` (`uid`),
    KEY `idx_audit_tenant_time` (`tenant_id`, `created_at`),
    KEY `idx_audit_entity`      (`tenant_id`, `entity_type`, `entity_id`),
    KEY `idx_audit_user`        (`tenant_id`, `user_id`, `created_at`),
    KEY `idx_audit_action`      (`tenant_id`, `action`, `created_at`),
    KEY `idx_audit_severity`    (`severity`, `created_at`) COMMENT 'Critical-event alerting',
    KEY `idx_audit_request`     (`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/068_create_activity_logs.sql =====
-- 068_create_activity_logs.sql
-- Lightweight "recent activity" feed for dashboards. Deliberately SEPARATE from
-- audit_logs: this one is high-volume, low-value, and safe to prune monthly.
-- Mixing the two would make the security trail expensive to keep.

CREATE TABLE `activity_logs` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`   BIGINT UNSIGNED NOT NULL,
    `user_id`     BIGINT UNSIGNED NULL,
    `activity`    VARCHAR(120)    NOT NULL,
    `entity_type` VARCHAR(60)     NULL,
    `entity_id`   BIGINT UNSIGNED NULL,
    `summary`     VARCHAR(255)    NULL,
    `icon`        VARCHAR(40)     NULL,
    `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    KEY `idx_activity_tenant_time` (`tenant_id`, `created_at`),
    KEY `idx_activity_user`        (`tenant_id`, `user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/069_create_api_logs.sql =====
-- 069_create_api_logs.sql
-- SAMPLED in production (config: api.log_sample_rate), full in development.
-- Logging every request at scale would outgrow the attendance table itself.
--
-- Request and response BODIES are never stored - they contain student PII and
-- occasionally credentials. Only shape and timing.

CREATE TABLE `api_logs` (
    `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `request_id`   CHAR(26)        NOT NULL,
    `tenant_id`    BIGINT UNSIGNED NULL,
    `user_id`      BIGINT UNSIGNED NULL,

    `method`       VARCHAR(10)     NOT NULL,
    `path`         VARCHAR(255)    NOT NULL,
    `route_name`   VARCHAR(120)    NULL COMMENT 'Normalised pattern, so ids do not fragment the index',
    `status_code`  SMALLINT UNSIGNED NOT NULL,
    `duration_ms`  INT UNSIGNED    NOT NULL,
    `db_queries`   SMALLINT UNSIGNED NULL,
    `memory_kb`    INT UNSIGNED    NULL,

    `ip_address`   VARBINARY(16)   NULL,
    `user_agent`   VARCHAR(255)    NULL,
    `error_code`   VARCHAR(60)     NULL,
    `created_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    KEY `idx_api_request`  (`request_id`),
    KEY `idx_api_tenant`   (`tenant_id`, `created_at`),
    KEY `idx_api_slow`     (`duration_ms`, `created_at`) COMMENT 'Slow endpoint analysis',
    KEY `idx_api_errors`   (`status_code`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/070_create_error_logs.sql =====
-- 070_create_error_logs.sql
-- PLATFORM SCOPE. FINGERPRINTED: identical exceptions increment occurrences
-- rather than inserting a new row, so one broken endpoint hit 40,000 times is
-- one row, not 40,000. Without this, a single bug can fill the disk.

CREATE TABLE `error_logs` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `fingerprint`   CHAR(64)        NOT NULL COMMENT 'SHA-256 of class + file + line + normalised message',
    `tenant_id`     BIGINT UNSIGNED NULL,
    `user_id`       BIGINT UNSIGNED NULL,

    `level`         ENUM('warning','error','critical','emergency') NOT NULL DEFAULT 'error',
    `exception_class` VARCHAR(191)  NULL,
    `message`       VARCHAR(1000)   NOT NULL,
    `file`          VARCHAR(255)    NULL,
    `line`          INT UNSIGNED    NULL,
    `stack_trace`   MEDIUMTEXT      NULL COMMENT 'Server-side only - never returned in an API response',
    `context`       JSON            NULL,

    `request_id`    CHAR(26)        NULL,
    `method`        VARCHAR(10)     NULL,
    `path`          VARCHAR(255)    NULL,

    `occurrences`   INT UNSIGNED    NOT NULL DEFAULT 1,
    `first_seen_at` TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_seen_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `resolved_at`   TIMESTAMP       NULL,
    `resolved_by`   BIGINT UNSIGNED NULL,
    `notes`         VARCHAR(500)    NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_error_fingerprint` (`fingerprint`),
    KEY `idx_errors_recent`    (`last_seen_at`),
    KEY `idx_errors_unresolved`(`resolved_at`, `level`, `last_seen_at`),
    KEY `idx_errors_tenant`    (`tenant_id`, `last_seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/071_create_jobs.sql =====
-- 071_create_jobs.sql
-- PLATFORM SCOPE. Generic background queue behind QueueInterface. The database
-- driver ships in v1 because shared hosting has no Redis; swapping to Redis
-- later replaces the driver, not the callers.
--
-- Claiming uses SELECT ... FOR UPDATE SKIP LOCKED (MySQL 8), which is why
-- reserved_at exists as a separate column from available_at.

CREATE TABLE `jobs` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`           CHAR(26)        NOT NULL,
    `queue`         VARCHAR(60)     NOT NULL DEFAULT 'default',
    `tenant_id`     BIGINT UNSIGNED NULL,
    `job_class`     VARCHAR(191)    NOT NULL,
    `payload`       MEDIUMTEXT      NOT NULL,
    `priority`      TINYINT UNSIGNED NOT NULL DEFAULT 5,
    `attempts`      TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts`  TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `available_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Backoff delay',
    `reserved_at`   TIMESTAMP       NULL,
    `reserved_by`   VARCHAR(60)     NULL COMMENT 'Worker identifier, for reclaiming crashed runs',
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_jobs_uid` (`uid`),
    KEY `idx_jobs_reserve` (`queue`, `reserved_at`, `available_at`, `priority`, `id`),
    KEY `idx_jobs_stuck`   (`reserved_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/072_create_failed_jobs.sql =====
-- 072_create_failed_jobs.sql
-- PLATFORM SCOPE. Dead-letter queue. Rows are kept, not deleted - a job that
-- failed five times is evidence, and it can be retried after a fix.

CREATE TABLE `failed_jobs` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`           CHAR(26)        NOT NULL,
    `queue`         VARCHAR(60)     NOT NULL,
    `tenant_id`     BIGINT UNSIGNED NULL,
    `job_class`     VARCHAR(191)    NOT NULL,
    `payload`       MEDIUMTEXT      NOT NULL,
    `exception`     MEDIUMTEXT      NULL,
    `attempts`      TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `failed_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `retried_at`    TIMESTAMP       NULL,
    `retried_by`    BIGINT UNSIGNED NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_failed_jobs_uid` (`uid`),
    KEY `idx_failed_queue` (`queue`, `failed_at`),
    KEY `idx_failed_tenant` (`tenant_id`, `failed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/073_create_backups.sql =====
-- 073_create_backups.sql
-- PLATFORM SCOPE. A backup row is only trustworthy once verified_at is set and
-- shipped_at proves it left this server. A backup sitting beside the database
-- it protects is not a backup - it dies with the account.

CREATE TABLE `backups` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`            CHAR(26)        NOT NULL,
    `type`           ENUM('database','files','full') NOT NULL DEFAULT 'database',
    `trigger`        ENUM('cron','manual') NOT NULL DEFAULT 'cron',
    `filename`       VARCHAR(191)    NOT NULL,
    `file_size`      BIGINT UNSIGNED NULL,
    `checksum_sha256` CHAR(64)       NULL,
    `is_encrypted`   TINYINT(1)      NOT NULL DEFAULT 1,

    `destination`    VARCHAR(60)     NULL COMMENT 'sftp | s3 | gdrive',
    `remote_path`    VARCHAR(255)    NULL,
    `shipped_at`     TIMESTAMP       NULL COMMENT 'Proof it left this server',
    `local_deleted_at` TIMESTAMP     NULL,

    `status`         ENUM('running','completed','failed','verified') NOT NULL DEFAULT 'running',
    `verified_at`    TIMESTAMP       NULL COMMENT 'Set by the weekly test-restore',
    `verification_note` VARCHAR(255) NULL,
    `table_count`    SMALLINT UNSIGNED NULL,
    `row_count`      BIGINT UNSIGNED NULL COMMENT 'Sanity check against the live database',

    `started_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `finished_at`    TIMESTAMP       NULL,
    `duration_sec`   INT UNSIGNED    NULL,
    `error_message`  VARCHAR(500)    NULL,
    `triggered_by`   BIGINT UNSIGNED NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_backups_uid` (`uid`),
    KEY `idx_backups_status` (`status`, `started_at`),
    KEY `idx_backups_type`   (`type`, `started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/074_create_cron_runs.sql =====
-- 074_create_cron_runs.sql
-- PLATFORM SCOPE. HEARTBEAT MONITORING.
--
-- Silent cron failure is the most common invisible production bug on shared
-- hosting: nothing errors, mail simply stops going out and nobody notices for a
-- week. A daily check alerts if any command has not completed within twice its
-- expected interval - which is only possible because every run lands here.

CREATE TABLE `cron_runs` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `command`        VARCHAR(80)     NOT NULL,
    `status`         ENUM('running','success','failed','skipped_locked') NOT NULL DEFAULT 'running',
    `started_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `finished_at`    TIMESTAMP       NULL,
    `duration_sec`   INT UNSIGNED    NULL,
    `exit_code`      SMALLINT        NULL,
    `items_processed` INT UNSIGNED   NOT NULL DEFAULT 0,
    `items_failed`   INT UNSIGNED    NOT NULL DEFAULT 0,
    `output_summary` VARCHAR(1000)   NULL,
    `error_message`  VARCHAR(1000)   NULL,
    `memory_peak_kb` INT UNSIGNED    NULL,
    `host`           VARCHAR(60)     NULL COMMENT 'Distinguishes workers once there is more than one server',

    PRIMARY KEY (`id`),
    KEY `idx_cron_command` (`command`, `started_at`),
    KEY `idx_cron_status`  (`status`, `started_at`),
    KEY `idx_cron_heartbeat` (`command`, `status`, `finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/075_create_imports.sql =====
-- 075_create_imports.sql
-- CSV / Excel imports of students and faculty (brief section 10).
--
-- Real school data is messy: merged cells, dates in four formats, duplicate
-- admission numbers, blank rows. The import therefore runs as a DRY RUN first
-- (status = validated) and only commits after the admin reviews the preview.
-- Errors are collected per row rather than aborting the whole file - one bad
-- row out of 800 must not cost the user the other 799.

CREATE TABLE `imports` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `type`             ENUM('students','faculty','guardians','attendance','subjects','timetable') NOT NULL,
    `file_id`          BIGINT UNSIGNED NOT NULL,

    `status`           ENUM('pending','validating','validated','importing','completed','failed','cancelled')
                       NOT NULL DEFAULT 'pending',
    `is_dry_run`       TINYINT(1)      NOT NULL DEFAULT 1,

    `total_rows`       INT UNSIGNED    NOT NULL DEFAULT 0,
    `processed_rows`   INT UNSIGNED    NOT NULL DEFAULT 0,
    `success_rows`     INT UNSIGNED    NOT NULL DEFAULT 0,
    `failed_rows`      INT UNSIGNED    NOT NULL DEFAULT 0,
    `skipped_rows`     INT UNSIGNED    NOT NULL DEFAULT 0,

    `column_mapping`   JSON            NULL COMMENT 'Spreadsheet header -> database field',
    `options`          JSON            NULL COMMENT 'e.g. update_existing, default_academic_year',
    `error_report_id`  BIGINT UNSIGNED NULL COMMENT 'Downloadable per-row error file',
    `error_summary`    JSON            NULL,

    `academic_year_id` INT UNSIGNED    NULL,
    `started_at`       TIMESTAMP       NULL,
    `finished_at`      TIMESTAMP       NULL,
    `imported_by`      BIGINT UNSIGNED NOT NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_imports_uid` (`uid`),
    KEY `idx_imports_tenant` (`tenant_id`, `status`, `created_at`),
    KEY `idx_imports_file`   (`tenant_id`, `file_id`),
    CONSTRAINT `fk_imports_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_imports_file`
        FOREIGN KEY (`tenant_id`, `file_id`) REFERENCES `file_storage` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/076_create_report_jobs.sql =====
-- 076_create_report_jobs.sql
-- ASYNCHRONOUS REPORT GENERATION.
--
-- On shared hosting, Dompdf over a 3,000-row table will exceed both
-- max_execution_time and memory_limit. Anything above the synchronous threshold
-- (see the architecture plan, section 20.2) becomes a row here, is generated by
-- cron in a CLI process with different limits, and the user is notified with a
-- download link valid for 48 hours.

CREATE TABLE `report_jobs` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`           CHAR(26)        NOT NULL,
    `tenant_id`     BIGINT UNSIGNED NOT NULL,
    `requested_by`  BIGINT UNSIGNED NOT NULL,

    `report_type`   VARCHAR(80)     NOT NULL COMMENT 'attendance.monthly, student.certificate, school.summary',
    `format`        ENUM('pdf','xlsx','csv','html') NOT NULL DEFAULT 'pdf',
    `parameters`    JSON            NOT NULL COMMENT 'Filters, re-validated at generation time - never trusted as stored',

    `status`        ENUM('queued','processing','completed','failed','expired') NOT NULL DEFAULT 'queued',
    `progress`      TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `file_id`       BIGINT UNSIGNED NULL,
    `row_count`     INT UNSIGNED    NULL,
    `error_message` VARCHAR(500)    NULL,

    `started_at`    TIMESTAMP       NULL,
    `finished_at`   TIMESTAMP       NULL,
    `duration_sec`  INT UNSIGNED    NULL,
    `expires_at`    TIMESTAMP       NULL COMMENT 'File deleted by cron after this',
    `downloaded_at` TIMESTAMP       NULL,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_report_jobs_uid` (`uid`),
    KEY `idx_report_queue`  (`status`, `created_at`),
    KEY `idx_report_tenant` (`tenant_id`, `requested_by`, `created_at`),
    KEY `idx_report_expiry` (`expires_at`),
    CONSTRAINT `fk_report_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_report_requester`
        FOREIGN KEY (`tenant_id`, `requested_by`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_report_file`
        FOREIGN KEY (`tenant_id`, `file_id`) REFERENCES `file_storage` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/077_create_support_tickets.sql =====
-- 077_create_support_tickets.sql
-- School -> platform support. Also the landing point for WordPress signup leads
-- (see the WordPress integration section of the architecture plan).

CREATE TABLE `support_tickets` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`           CHAR(26)        NOT NULL,
    `ticket_no`     VARCHAR(30)     NOT NULL COMMENT 'SAMS-2026-00042',
    `tenant_id`     BIGINT UNSIGNED NULL COMMENT 'NULL for a signup lead - no tenant exists yet',

    `subject`       VARCHAR(200)    NOT NULL,
    `category`      ENUM('technical','billing','feature_request','bug','account','signup_lead','other')
                    NOT NULL DEFAULT 'technical',
    `priority`      ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal',
    `status`        ENUM('open','in_progress','waiting_customer','resolved','closed') NOT NULL DEFAULT 'open',

    `opened_by`     BIGINT UNSIGNED NULL,
    `contact_name`  VARCHAR(150)    NULL COMMENT 'For leads with no user account',
    `contact_email` VARCHAR(191)    NULL,
    `contact_phone` VARCHAR(20)     NULL,

    `assigned_to`   BIGINT UNSIGNED NULL,
    `first_response_at` TIMESTAMP   NULL,
    `resolved_at`   TIMESTAMP       NULL,
    `closed_at`     TIMESTAMP       NULL,
    `satisfaction`  TINYINT UNSIGNED NULL COMMENT '1-5',

    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tickets_uid`    (`uid`),
    UNIQUE KEY `uq_tickets_number` (`ticket_no`),
    KEY `idx_tickets_tenant`   (`tenant_id`, `status`, `created_at`),
    KEY `idx_tickets_queue`    (`status`, `priority`, `created_at`),
    KEY `idx_tickets_assignee` (`assigned_to`, `status`),
    CONSTRAINT `fk_tickets_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ===== migrations/078_create_support_ticket_messages.sql =====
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

