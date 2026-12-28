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
