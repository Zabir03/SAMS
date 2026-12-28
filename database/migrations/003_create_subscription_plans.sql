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
