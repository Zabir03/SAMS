-- 070_create_error_logs.sql
-- PLATFORM SCOPE. FINGERPRINTED: identical exceptions increment occurrences
-- rather than inserting a new row, so one broken endpoint hit 40,000 times is
-- one row, not 40,000. Without this, a single bug can fill the disk.

CREATE TABLE `error_logs` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `fingerprint`   CHAR(64)        NOT NULL COMMENT 'SHA-256 of class + file + line + normalised message',
    `tenant_id`     BIGINT UNSIGNED NULL,
    `user_id`       BIGINT UNSIGNED NULL,

    `level`         ENUM('warning','error','critical','emergency') NOT NULL DEFAULT 'error',
    `exception_class` VARCHAR(191)  NULL,
    `message`       VARCHAR(1000)   NOT NULL,
    `file`          VARCHAR(255)    NULL,
    `line`          INT UNSIGNED    NULL,
    `stack_trace`   MEDIUMTEXT      NULL COMMENT 'Server-side only - never returned in an API response',
    `context`       JSON            NULL,

    `request_id`    CHAR(26)        NULL,
    `method`        VARCHAR(10)     NULL,
    `path`          VARCHAR(255)    NULL,

    `occurrences`   INT UNSIGNED    NOT NULL DEFAULT 1,
    `first_seen_at` TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_seen_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `resolved_at`   TIMESTAMP       NULL,
    `resolved_by`   BIGINT UNSIGNED NULL,
    `notes`         VARCHAR(500)    NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_error_fingerprint` (`fingerprint`),
    KEY `idx_errors_recent`    (`last_seen_at`),
    KEY `idx_errors_unresolved`(`resolved_at`, `level`, `last_seen_at`),
    KEY `idx_errors_tenant`    (`tenant_id`, `last_seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
