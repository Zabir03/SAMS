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
