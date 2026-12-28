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
