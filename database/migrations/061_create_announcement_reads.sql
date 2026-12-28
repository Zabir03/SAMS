-- 061_create_announcement_reads.sql
-- Read receipts. Single-column FK to announcements for the reason explained in
-- migration 060 (nullable parent tenant_id).

CREATE TABLE `announcement_reads` (
    `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`       BIGINT UNSIGNED NULL,
    `announcement_id` BIGINT UNSIGNED NOT NULL,
    `user_id`         BIGINT UNSIGNED NOT NULL,
    `read_at`         TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_announcement_read` (`announcement_id`, `user_id`),
    KEY `idx_ann_reads_user` (`user_id`, `read_at`),
    CONSTRAINT `fk_ann_reads_announcement`
        FOREIGN KEY (`announcement_id`) REFERENCES `announcements` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ann_reads_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
