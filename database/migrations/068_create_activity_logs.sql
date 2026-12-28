-- 068_create_activity_logs.sql
-- Lightweight "recent activity" feed for dashboards. Deliberately SEPARATE from
-- audit_logs: this one is high-volume, low-value, and safe to prune monthly.
-- Mixing the two would make the security trail expensive to keep.

CREATE TABLE `activity_logs` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`   BIGINT UNSIGNED NOT NULL,
    `user_id`     BIGINT UNSIGNED NULL,
    `activity`    VARCHAR(120)    NOT NULL,
    `entity_type` VARCHAR(60)     NULL,
    `entity_id`   BIGINT UNSIGNED NULL,
    `summary`     VARCHAR(255)    NULL,
    `icon`        VARCHAR(40)     NULL,
    `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    KEY `idx_activity_tenant_time` (`tenant_id`, `created_at`),
    KEY `idx_activity_user`        (`tenant_id`, `user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
