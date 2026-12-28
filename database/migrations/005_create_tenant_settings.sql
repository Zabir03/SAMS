-- 005_create_tenant_settings.sql
-- TENANT SCOPE. Per-school configuration as key/value.
-- This is where the attendance percentage formula lives (risk #13 in the plan).

CREATE TABLE `tenant_settings` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`     BIGINT UNSIGNED NOT NULL,
    `setting_key`   VARCHAR(80)     NOT NULL,
    `setting_value` TEXT            NULL,
    `value_type`    ENUM('string','int','float','bool','json','date','time') NOT NULL DEFAULT 'string',
    `group_name`    VARCHAR(50)     NOT NULL DEFAULT 'general'
                    COMMENT 'general | attendance | academic | notification | security',
    `is_editable`   TINYINT(1)      NOT NULL DEFAULT 1 COMMENT '0 = Super Admin only',
    `updated_by`    BIGINT UNSIGNED NULL,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tenant_setting` (`tenant_id`, `setting_key`),
    KEY `idx_tenant_settings_group` (`tenant_id`, `group_name`),
    CONSTRAINT `fk_tenant_settings_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
