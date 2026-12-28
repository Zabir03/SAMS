-- 028_create_streams.sql
-- Science / Commerce / Arts. A school may add its own (e.g. Vocational).

CREATE TABLE `streams` (
    `id`            INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`           CHAR(26)        NOT NULL,
    `tenant_id`     BIGINT UNSIGNED NOT NULL,
    `name`          VARCHAR(50)     NOT NULL,
    `code`          VARCHAR(20)     NULL COMMENT 'SCI, COM, ART',
    `description`   VARCHAR(255)    NULL,
    `display_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active`     TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`    TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_streams_uid`         (`uid`),
    UNIQUE KEY `uq_streams_tenant_name` (`tenant_id`, `name`),
    UNIQUE KEY `uq_streams_tenant_id`   (`tenant_id`, `id`),
    KEY `idx_streams_tenant_active` (`tenant_id`, `is_active`),
    CONSTRAINT `fk_streams_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
