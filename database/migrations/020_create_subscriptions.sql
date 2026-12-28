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
