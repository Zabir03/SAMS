-- 023_create_payments.sql
-- NO raw card data is ever stored here. Checkout is hosted by the gateway,
-- which keeps SAMS in PCI-DSS SAQ-A scope only.
-- uq_payments_gateway_payment is the second of three duplicate-payment guards.

CREATE TABLE `payments` (
    `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`                CHAR(26)        NOT NULL,
    `tenant_id`          BIGINT UNSIGNED NOT NULL,
    `invoice_id`         BIGINT UNSIGNED NULL,
    `subscription_id`    BIGINT UNSIGNED NULL,

    `gateway`            VARCHAR(30)     NOT NULL COMMENT 'razorpay | stripe | manual',
    `gateway_order_id`   VARCHAR(120)    NULL,
    `gateway_payment_id` VARCHAR(120)    NULL,
    `gateway_signature`  VARCHAR(255)    NULL,
    `idempotency_key`    CHAR(36)        NULL,

    `amount`             DECIMAL(12,2)   NOT NULL,
    `currency`           CHAR(3)         NOT NULL DEFAULT 'INR',
    `status`             ENUM('created','pending','authorized','captured','failed','refunded','partially_refunded')
                         NOT NULL DEFAULT 'created',
    `method`             VARCHAR(40)     NULL COMMENT 'upi | card | netbanking | wallet | neft | cheque',
    `failure_reason`     VARCHAR(255)    NULL,

    `verified_at`        TIMESTAMP       NULL COMMENT 'Set only after SERVER-SIDE verification',
    `verified_source`    ENUM('callback','webhook','reconciliation','manual') NULL,
    `paid_at`            TIMESTAMP       NULL,
    `refunded_amount`    DECIMAL(12,2)   NOT NULL DEFAULT 0.00,

    `reference_no`       VARCHAR(120)    NULL COMMENT 'Cheque/NEFT reference for manual payments',
    `approved_by`        BIGINT UNSIGNED NULL COMMENT 'Super Admin who approved a manual payment',
    `gateway_response`   JSON            NULL COMMENT 'Sanitised payload for dispute resolution',

    `created_by`         BIGINT UNSIGNED NULL,
    `created_at`         TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`         TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_payments_uid`             (`uid`),
    UNIQUE KEY `uq_payments_gateway_payment` (`gateway`, `gateway_payment_id`),
    UNIQUE KEY `uq_payments_idempotency`     (`idempotency_key`),
    KEY `idx_payments_tenant`  (`tenant_id`, `status`, `created_at`),
    KEY `idx_payments_invoice` (`tenant_id`, `invoice_id`),
    KEY `idx_payments_order`   (`gateway_order_id`),
    CONSTRAINT `fk_payments_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_payments_invoice`
        FOREIGN KEY (`tenant_id`, `invoice_id`) REFERENCES `invoices` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_payments_subscription`
        FOREIGN KEY (`subscription_id`) REFERENCES `subscriptions` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
