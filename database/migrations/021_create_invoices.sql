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
