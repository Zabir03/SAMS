-- 035_create_guardians.sql
-- TENANT SCOPE. 1:1 extension of `users` for the Parent role.
-- One guardian may have several children (see parent_students), and a child may
-- have several guardians. Neither side is 1:1, which is why this is not a
-- column on `students`.

CREATE TABLE `guardians` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`            CHAR(26)        NOT NULL,
    `tenant_id`      BIGINT UNSIGNED NOT NULL,
    `user_id`        BIGINT UNSIGNED NOT NULL,

    `occupation`     VARCHAR(100)    NULL,
    `organization`   VARCHAR(150)    NULL,
    `annual_income`  DECIMAL(12,2)   NULL COMMENT 'Optional; some boards require it for scholarships',
    `qualification`  VARCHAR(100)    NULL,
    `phone_alt`      VARCHAR(20)     NULL,
    `whatsapp`       VARCHAR(20)     NULL,

    `address_line1`  VARCHAR(191)    NULL,
    `address_line2`  VARCHAR(191)    NULL,
    `city`           VARCHAR(100)    NULL,
    `state`          VARCHAR(100)    NULL,
    `postal_code`    VARCHAR(20)     NULL,

    `id_proof_type`  VARCHAR(40)     NULL,
    `id_proof_last4` CHAR(4)         NULL COMMENT 'Last 4 digits ONLY. Never store a full government ID.',

    `created_by`     BIGINT UNSIGNED NULL,
    `updated_by`     BIGINT UNSIGNED NULL,
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`     TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_guardians_uid`       (`uid`),
    UNIQUE KEY `uq_guardians_user`      (`user_id`),
    UNIQUE KEY `uq_guardians_tenant_id` (`tenant_id`, `id`),
    KEY `idx_guardians_tenant` (`tenant_id`, `deleted_at`),
    CONSTRAINT `fk_guardians_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_guardians_user`
        FOREIGN KEY (`tenant_id`, `user_id`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
