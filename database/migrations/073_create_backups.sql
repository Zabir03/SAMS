-- 073_create_backups.sql
-- PLATFORM SCOPE. A backup row is only trustworthy once verified_at is set and
-- shipped_at proves it left this server. A backup sitting beside the database
-- it protects is not a backup - it dies with the account.

CREATE TABLE `backups` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`            CHAR(26)        NOT NULL,
    `type`           ENUM('database','files','full') NOT NULL DEFAULT 'database',
    `trigger`        ENUM('cron','manual') NOT NULL DEFAULT 'cron',
    `filename`       VARCHAR(191)    NOT NULL,
    `file_size`      BIGINT UNSIGNED NULL,
    `checksum_sha256` CHAR(64)       NULL,
    `is_encrypted`   TINYINT(1)      NOT NULL DEFAULT 1,

    `destination`    VARCHAR(60)     NULL COMMENT 'sftp | s3 | gdrive',
    `remote_path`    VARCHAR(255)    NULL,
    `shipped_at`     TIMESTAMP       NULL COMMENT 'Proof it left this server',
    `local_deleted_at` TIMESTAMP     NULL,

    `status`         ENUM('running','completed','failed','verified') NOT NULL DEFAULT 'running',
    `verified_at`    TIMESTAMP       NULL COMMENT 'Set by the weekly test-restore',
    `verification_note` VARCHAR(255) NULL,
    `table_count`    SMALLINT UNSIGNED NULL,
    `row_count`      BIGINT UNSIGNED NULL COMMENT 'Sanity check against the live database',

    `started_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `finished_at`    TIMESTAMP       NULL,
    `duration_sec`   INT UNSIGNED    NULL,
    `error_message`  VARCHAR(500)    NULL,
    `triggered_by`   BIGINT UNSIGNED NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_backups_uid` (`uid`),
    KEY `idx_backups_status` (`status`, `started_at`),
    KEY `idx_backups_type`   (`type`, `started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
