-- 018_create_rate_limits.sql
-- PLATFORM SCOPE. Sliding-window counters for v1 (no Redis on shared hosting).
-- RateLimiterInterface means swapping this for Redis later touches one class.

CREATE TABLE `rate_limits` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `bucket_key`    VARCHAR(191)    NOT NULL COMMENT 'e.g. login:ip:1.2.3.4 | write:user:9812',
    `hits`          INT UNSIGNED    NOT NULL DEFAULT 1,
    `window_start`  TIMESTAMP       NOT NULL,
    `expires_at`    TIMESTAMP       NOT NULL,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rate_bucket` (`bucket_key`, `window_start`),
    KEY `idx_rate_expiry` (`expires_at`) COMMENT 'Hourly cleanup'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
