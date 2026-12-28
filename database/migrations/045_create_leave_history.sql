-- 045_create_leave_history.sql
-- Append-only status trail. "Who approved this and when" must survive any
-- later edit to the leave request itself.

CREATE TABLE `leave_history` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `leave_request_id` BIGINT UNSIGNED NOT NULL,
    `action`           ENUM('submitted','approved','rejected','cancelled','edited','reopened') NOT NULL,
    `from_status`      VARCHAR(20)     NULL,
    `to_status`        VARCHAR(20)     NULL,
    `actor_id`         BIGINT UNSIGNED NULL COMMENT 'NULL = system',
    `note`             VARCHAR(500)    NULL,
    `ip_address`       VARBINARY(16)   NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    KEY `idx_leave_hist_request` (`tenant_id`, `leave_request_id`, `created_at`),
    CONSTRAINT `fk_leave_hist_request`
        FOREIGN KEY (`tenant_id`, `leave_request_id`) REFERENCES `leave_requests` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
