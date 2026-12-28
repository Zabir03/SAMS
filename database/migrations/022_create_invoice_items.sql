-- 022_create_invoice_items.sql

CREATE TABLE `invoice_items` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`     BIGINT UNSIGNED NOT NULL,
    `invoice_id`    BIGINT UNSIGNED NOT NULL,
    `description`   VARCHAR(255)    NOT NULL,
    `hsn_sac`       VARCHAR(20)     NULL COMMENT 'Indian tax classification code',
    `quantity`      DECIMAL(10,2)   NOT NULL DEFAULT 1.00,
    `unit_price`    DECIMAL(12,2)   NOT NULL,
    `discount`      DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
    `tax_percent`   DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    `line_total`    DECIMAL(12,2)   NOT NULL,
    `display_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    KEY `idx_invoice_items_invoice` (`tenant_id`, `invoice_id`),
    -- COMPOSITE FK: an item can never attach to another tenant's invoice.
    CONSTRAINT `fk_invoice_items_invoice`
        FOREIGN KEY (`tenant_id`, `invoice_id`) REFERENCES `invoices` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
