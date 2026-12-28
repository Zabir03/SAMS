-- 001_create_migrations_table.sql
-- The migration ledger. Applied first, tracked by itself.
-- Platform scope (no tenant_id).

CREATE TABLE IF NOT EXISTS `migrations` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `filename`    VARCHAR(191) NOT NULL,
    `batch`       INT UNSIGNED NOT NULL,
    `checksum`    CHAR(64)     NOT NULL COMMENT 'SHA-256 of file contents; detects edited migrations',
    `executed_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `duration_ms` INT UNSIGNED NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_migrations_filename` (`filename`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
