-- 069_create_api_logs.sql
-- SAMPLED in production (config: api.log_sample_rate), full in development.
-- Logging every request at scale would outgrow the attendance table itself.
--
-- Request and response BODIES are never stored - they contain student PII and
-- occasionally credentials. Only shape and timing.

CREATE TABLE `api_logs` (
    `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `request_id`   CHAR(26)        NOT NULL,
    `tenant_id`    BIGINT UNSIGNED NULL,
    `user_id`      BIGINT UNSIGNED NULL,

    `method`       VARCHAR(10)     NOT NULL,
    `path`         VARCHAR(255)    NOT NULL,
    `route_name`   VARCHAR(120)    NULL COMMENT 'Normalised pattern, so ids do not fragment the index',
    `status_code`  SMALLINT UNSIGNED NOT NULL,
    `duration_ms`  INT UNSIGNED    NOT NULL,
    `db_queries`   SMALLINT UNSIGNED NULL,
    `memory_kb`    INT UNSIGNED    NULL,

    `ip_address`   VARBINARY(16)   NULL,
    `user_agent`   VARCHAR(255)    NULL,
    `error_code`   VARCHAR(60)     NULL,
    `created_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    KEY `idx_api_request`  (`request_id`),
    KEY `idx_api_tenant`   (`tenant_id`, `created_at`),
    KEY `idx_api_slow`     (`duration_ms`, `created_at`) COMMENT 'Slow endpoint analysis',
    KEY `idx_api_errors`   (`status_code`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
