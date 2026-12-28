-- 056_create_assignment_attachments.sql
-- Join table to file_storage. RESTRICT on the file side: files are unlinked
-- first, then removed by the cleanup cron, never yanked out from under a row.

CREATE TABLE `assignment_attachments` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`     BIGINT UNSIGNED NOT NULL,
    `assignment_id` BIGINT UNSIGNED NOT NULL,
    `file_id`       BIGINT UNSIGNED NOT NULL,
    `display_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_assign_attachment` (`tenant_id`, `assignment_id`, `file_id`),
    KEY `idx_assign_att_file` (`tenant_id`, `file_id`),
    CONSTRAINT `fk_assign_att_assignment`
        FOREIGN KEY (`tenant_id`, `assignment_id`) REFERENCES `assignments` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_assign_att_file`
        FOREIGN KEY (`tenant_id`, `file_id`) REFERENCES `file_storage` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
