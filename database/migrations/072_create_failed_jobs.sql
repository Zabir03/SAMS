-- 072_create_failed_jobs.sql
-- PLATFORM SCOPE. Dead-letter queue. Rows are kept, not deleted - a job that
-- failed five times is evidence, and it can be retried after a fix.

CREATE TABLE `failed_jobs` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`           CHAR(26)        NOT NULL,
    `queue`         VARCHAR(60)     NOT NULL,
    `tenant_id`     BIGINT UNSIGNED NULL,
    `job_class`     VARCHAR(191)    NOT NULL,
    `payload`       MEDIUMTEXT      NOT NULL,
    `exception`     MEDIUMTEXT      NULL,
    `attempts`      TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `failed_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `retried_at`    TIMESTAMP       NULL,
    `retried_by`    BIGINT UNSIGNED NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_failed_jobs_uid` (`uid`),
    KEY `idx_failed_queue` (`queue`, `failed_at`),
    KEY `idx_failed_tenant` (`tenant_id`, `failed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
