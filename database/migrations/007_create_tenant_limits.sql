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
