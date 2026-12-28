-- 058_create_study_materials.sql
-- PDFs, notes, slides, images, archives and video LINKS (brief section 19).
--
-- Video links are stored as text and rendered client-side. They are never
-- fetched server-side - that would open an SSRF hole, and there is no reason
-- for the server to retrieve a YouTube URL.

CREATE TABLE `study_materials` (
    `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`              CHAR(26)        NOT NULL,
    `tenant_id`        BIGINT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED    NOT NULL,

    `class_id`         INT UNSIGNED    NOT NULL,
    `section_id`       INT UNSIGNED    NULL COMMENT 'NULL = all sections',
    `stream_id`        INT UNSIGNED    NULL,
    `subject_id`       INT UNSIGNED    NULL,
    `faculty_id`       BIGINT UNSIGNED NOT NULL,

    `title`            VARCHAR(200)    NOT NULL,
    `description`      TEXT            NULL,
    `type`             ENUM('file','link','video') NOT NULL DEFAULT 'file',
    `external_url`     VARCHAR(500)    NULL COMMENT 'Rendered client-side only; never fetched by the server',
    `chapter`          VARCHAR(120)    NULL,

    `is_published`     TINYINT(1)      NOT NULL DEFAULT 1,
    `available_from`   DATE            NULL,
    `available_until`  DATE            NULL,
    `download_count`   INT UNSIGNED    NOT NULL DEFAULT 0,

    `created_by`       BIGINT UNSIGNED NOT NULL,
    `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`       TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_materials_uid`       (`uid`),
    UNIQUE KEY `uq_materials_tenant_id` (`tenant_id`, `id`),
    KEY `idx_material_target` (`tenant_id`, `class_id`, `section_id`, `subject_id`, `created_at`),
    KEY `idx_material_faculty`(`tenant_id`, `faculty_id`, `created_at`),
    CONSTRAINT `fk_material_year`
        FOREIGN KEY (`tenant_id`, `academic_year_id`) REFERENCES `academic_years` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_material_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_material_section`
        FOREIGN KEY (`tenant_id`, `section_id`) REFERENCES `sections` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_material_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_material_subject`
        FOREIGN KEY (`tenant_id`, `subject_id`) REFERENCES `subjects` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_material_faculty`
        FOREIGN KEY (`tenant_id`, `faculty_id`) REFERENCES `faculty` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
