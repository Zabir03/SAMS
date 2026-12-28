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
