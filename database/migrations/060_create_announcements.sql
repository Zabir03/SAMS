-- 060_create_announcements.sql
-- DUAL SCOPE: tenant_id NULL = a PLATFORM announcement written by the Super
-- Admin and visible to every school. tenant_id set = a school announcement.
--
-- Because tenant_id is nullable here, announcement_reads uses a SINGLE-column
-- FK to announcements(id) rather than the composite pattern - a composite FK
-- cannot match a NULL parent tenant_id. Scoping is enforced in the repository,
-- which is the one place in the content schema where that is true.

CREATE TABLE `announcements` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`            CHAR(26)        NOT NULL,
    `tenant_id`      BIGINT UNSIGNED NULL COMMENT 'NULL = platform-wide announcement',

    `title`          VARCHAR(200)    NOT NULL,
    `content`        TEXT            NOT NULL,
    `excerpt`        VARCHAR(300)    NULL,
    `priority`       ENUM('normal','important','urgent') NOT NULL DEFAULT 'normal',

    `audience`       JSON            NOT NULL
                     COMMENT '{"roles":["student","parent"],"classes":[3,4],"sections":[]} - empty arrays mean "all"',
    `audience_type`  ENUM('all','role','class','section','custom') NOT NULL DEFAULT 'all',

    `publish_at`     TIMESTAMP       NULL,
    `expires_at`     TIMESTAMP       NULL,
    `status`         ENUM('draft','scheduled','published','expired','archived') NOT NULL DEFAULT 'draft',

    `attachment_id`  BIGINT UNSIGNED NULL,
    `is_pinned`      TINYINT(1)      NOT NULL DEFAULT 0,
    `notify_email`   TINYINT(1)      NOT NULL DEFAULT 0,
    `notified_at`    TIMESTAMP       NULL,
    `view_count`     INT UNSIGNED    NOT NULL DEFAULT 0,

    `created_by`     BIGINT UNSIGNED NOT NULL,
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`     TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_announcements_uid` (`uid`),
    KEY `idx_ann_tenant_publish` (`tenant_id`, `status`, `publish_at`, `expires_at`),
    KEY `idx_ann_scheduler`      (`status`, `publish_at`) COMMENT 'Cron publishes scheduled rows',
    KEY `idx_ann_creator`        (`created_by`),
    CONSTRAINT `fk_ann_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
