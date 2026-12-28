-- 004_create_plan_features.sql
-- PLATFORM SCOPE. Every subscription limit is a ROW here, never a constant in code.
-- limit_value = NULL means unlimited.

CREATE TABLE `plan_features` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `plan_id`      INT UNSIGNED NOT NULL,
    `feature_key`  VARCHAR(60)  NOT NULL COMMENT 'max_students, max_faculty, max_storage_mb, feature_sms, ...',
    `limit_value`  BIGINT       NULL     COMMENT 'NULL = unlimited; 0 = disabled; 1 = enabled for boolean features',
    `value_type`   ENUM('number','boolean') NOT NULL DEFAULT 'number',
    `label`        VARCHAR(120) NULL     COMMENT 'Display text for the pricing page',
    `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_plan_feature` (`plan_id`, `feature_key`),
    CONSTRAINT `fk_plan_features_plan`
        FOREIGN KEY (`plan_id`) REFERENCES `subscription_plans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
