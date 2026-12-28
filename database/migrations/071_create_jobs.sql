-- 071_create_jobs.sql
-- PLATFORM SCOPE. Generic background queue behind QueueInterface. The database
-- driver ships in v1 because shared hosting has no Redis; swapping to Redis
-- later replaces the driver, not the callers.
--
-- Claiming uses SELECT ... FOR UPDATE SKIP LOCKED (MySQL 8), which is why
-- reserved_at exists as a separate column from available_at.

CREATE TABLE `jobs` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`           CHAR(26)        NOT NULL,
    `queue`         VARCHAR(60)     NOT NULL DEFAULT 'default',
    `tenant_id`     BIGINT UNSIGNED NULL,
    `job_class`     VARCHAR(191)    NOT NULL,
    `payload`       MEDIUMTEXT      NOT NULL,
    `priority`      TINYINT UNSIGNED NOT NULL DEFAULT 5,
    `attempts`      TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts`  TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `available_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Backoff delay',
    `reserved_at`   TIMESTAMP       NULL,
    `reserved_by`   VARCHAR(60)     NULL COMMENT 'Worker identifier, for reclaiming crashed runs',
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_jobs_uid` (`uid`),
    KEY `idx_jobs_reserve` (`queue`, `reserved_at`, `available_at`, `priority`, `id`),
    KEY `idx_jobs_stuck`   (`reserved_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
