-- 008_create_platform_settings.sql
-- PLATFORM SCOPE. Super Admin only. Secrets stay in .env, NOT here.

CREATE TABLE `platform_settings` (
    `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `setting_key`   VARCHAR(80)  NOT NULL,
    `setting_value` TEXT         NULL,
    `value_type`    ENUM('string','int','float','bool','json','date','time') NOT NULL DEFAULT 'string',
                    -- date/time included to match tenant_settings. Settings like
                    -- attendance_cutoff_time are times, and an enum that cannot
                    -- express that forces a lie in the type column.
    `group_name`    VARCHAR(50)  NOT NULL DEFAULT 'general',
    `is_secret`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Masked in the UI and in API responses',
    `updated_by`    BIGINT UNSIGNED NULL,
    `created_at`    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_platform_setting` (`setting_key`),
    KEY `idx_platform_settings_group` (`group_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
