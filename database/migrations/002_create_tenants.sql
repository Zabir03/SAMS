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
