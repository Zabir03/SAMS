-- 059_create_study_material_files.sql

CREATE TABLE `study_material_files` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tenant_id`     BIGINT UNSIGNED NOT NULL,
    `material_id`   BIGINT UNSIGNED NOT NULL,
    `file_id`       BIGINT UNSIGNED NOT NULL,
    `display_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_material_file` (`tenant_id`, `material_id`, `file_id`),
    KEY `idx_material_files_file` (`tenant_id`, `file_id`),
    CONSTRAINT `fk_material_files_material`
        FOREIGN KEY (`tenant_id`, `material_id`) REFERENCES `study_materials` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_material_files_file`
        FOREIGN KEY (`tenant_id`, `file_id`) REFERENCES `file_storage` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
