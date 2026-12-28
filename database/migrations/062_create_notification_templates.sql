-- 062_create_notification_templates.sql
-- PLATFORM SCOPE. Reusable bodies with {{placeholders}}. A school may override
-- the subject line via tenant_settings; the template itself stays global so a
-- security-relevant mail (password reset) cannot be edited by a tenant.

CREATE TABLE `notification_templates` (
    `id`             SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `key_name`       VARCHAR(80)  NOT NULL COMMENT 'student.absent, leave.approved, subscription.expiring',
    `name`           VARCHAR(150) NOT NULL,
    `channel`        ENUM('database','mail','sms','all') NOT NULL DEFAULT 'all',
    `subject`        VARCHAR(200) NULL,
    `body_html`      TEXT         NULL,
    `body_text`      TEXT         NULL,
    `placeholders`   JSON         NULL COMMENT 'Documented variable list for the editor UI',
    `is_active`      TINYINT(1)   NOT NULL DEFAULT 1,
    `is_system`      TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'System templates cannot be disabled',
    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_template_key` (`key_name`, `channel`),
    KEY `idx_templates_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
