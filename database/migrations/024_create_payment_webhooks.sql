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
