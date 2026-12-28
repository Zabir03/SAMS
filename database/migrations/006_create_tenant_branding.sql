-- 006_create_tenant_branding.sql
-- TENANT SCOPE. One row per school (1:1).

CREATE TABLE `tenant_branding` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,

    `logo_path`        VARCHAR(255) NULL,
    `logo_dark_path`   VARCHAR(255) NULL,
    `favicon_path`     VARCHAR(255) NULL,
    `login_banner_path` VARCHAR(255) NULL,
    `report_header_path` VARCHAR(255) NULL COMMENT 'Letterhead strip printed on PDF reports',

    `primary_color`    CHAR(7)  NOT NULL DEFAULT '#0d6efd',
    `accent_color`     CHAR(7)  NOT NULL DEFAULT '#6610f2',
    `sidebar_style`    ENUM('light','dark') NOT NULL DEFAULT 'dark',
    `default_theme`    ENUM('light','dark','system') NOT NULL DEFAULT 'system',

    `login_message`    VARCHAR(255) NULL,
    `report_footer`    VARCHAR(255) NULL,
    `email_signature`  TEXT NULL,

    `created_at`       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_branding_tenant` (`tenant_id`),
    CONSTRAINT `fk_branding_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
