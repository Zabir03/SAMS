-- 051_create_file_storage.sql
-- TENANT SCOPE. The single registry for every uploaded file in the system.
-- Created FIRST in this group because attachments, materials, documents,
-- imports and reports all reference it.
--
-- SECURITY MODEL (brief sections 19 and 40):
--   * stored_name is a ULID + canonical extension. The user's filename is kept
--     in original_name for display ONLY and is never used on disk - that is
--     what kills path traversal and double-extension attacks at the source.
--   * storage_path is relative to the disk root, never absolute, so moving to
--     S3 later does not require rewriting rows.
--   * NO file is reachable by URL. Downloads go through an authenticated
--     controller that re-checks tenant + policy on every request.
--   * checksum_sha256 detects corruption and de-duplicates identical uploads.

CREATE TABLE `file_storage` (
    `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`             CHAR(26)        NOT NULL COMMENT 'The ONLY identifier ever exposed to a client',
    `tenant_id`       BIGINT UNSIGNED NOT NULL,
    `uploaded_by`     BIGINT UNSIGNED NOT NULL,

    `original_name`   VARCHAR(255)    NOT NULL COMMENT 'Display only - NEVER used to build a path',
    `stored_name`     VARCHAR(120)    NOT NULL COMMENT 'ULID + extension',
    `extension`       VARCHAR(10)     NOT NULL,
    `mime_type`       VARCHAR(120)    NOT NULL COMMENT 'From finfo content sniffing, not the client header',
    `file_size`       BIGINT UNSIGNED NOT NULL COMMENT 'Bytes; summed for the storage quota',
    `checksum_sha256` CHAR(64)        NOT NULL,

    `disk`            VARCHAR(20)     NOT NULL DEFAULT 'local' COMMENT 'local | s3 | r2 - enables gradual migration',
    `storage_path`    VARCHAR(255)    NOT NULL COMMENT 'Relative to the disk root',
    `visibility`      ENUM('private','tenant_public') NOT NULL DEFAULT 'private',

    `entity_type`     VARCHAR(40)     NULL COMMENT 'assignment | study_material | student_document | branding | import | report',
    `entity_id`       BIGINT UNSIGNED NULL,

    `download_count`  INT UNSIGNED    NOT NULL DEFAULT 0,
    `last_accessed_at` TIMESTAMP      NULL,
    `scan_status`     ENUM('pending','clean','rejected','skipped') NOT NULL DEFAULT 'skipped'
                      COMMENT 'Reserved for AV scanning; skipped on shared hosting',

    `unlinked_at`     TIMESTAMP       NULL COMMENT 'Owning record deleted; physical file removed by cron after a 7-day grace window',
    `created_at`      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`      TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_files_uid`         (`uid`),
    UNIQUE KEY `uq_files_tenant_id`   (`tenant_id`, `id`),
    UNIQUE KEY `uq_files_stored_name` (`stored_name`),
    KEY `idx_files_entity`      (`tenant_id`, `entity_type`, `entity_id`),
    KEY `idx_files_quota`       (`tenant_id`, `deleted_at`, `file_size`) COMMENT 'Storage quota sum',
    KEY `idx_files_uploader`    (`tenant_id`, `uploaded_by`, `created_at`),
    KEY `idx_files_orphan_scan` (`unlinked_at`),
    KEY `idx_files_checksum`    (`tenant_id`, `checksum_sha256`),
    CONSTRAINT `fk_files_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_files_uploader`
        FOREIGN KEY (`tenant_id`, `uploaded_by`) REFERENCES `users` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
