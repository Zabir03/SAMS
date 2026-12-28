-- 052_create_student_documents.sql
-- Deferred from Group 2 until file_storage existed.
-- Birth certificates, transfer certificates, photos, medical records - the most
-- sensitive PII in the system. Access is restricted to school admins and the
-- student's own linked guardians, enforced in FileAccessPolicy.

CREATE TABLE `student_documents` (
    `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`          CHAR(26)        NOT NULL,
    `tenant_id`    BIGINT UNSIGNED NOT NULL,
    `student_id`   BIGINT UNSIGNED NOT NULL,
    `file_id`      BIGINT UNSIGNED NOT NULL,

    `type`         ENUM('photo','birth_certificate','transfer_certificate','aadhaar','address_proof',
                        'medical','previous_marksheet','caste_certificate','other') NOT NULL,
    `title`        VARCHAR(150)    NOT NULL,
    `notes`        VARCHAR(255)    NULL,
    `is_verified`  TINYINT(1)      NOT NULL DEFAULT 0,
    `verified_by`  BIGINT UNSIGNED NULL,
    `verified_at`  TIMESTAMP       NULL,
    `expires_at`   DATE            NULL,

    `uploaded_by`  BIGINT UNSIGNED NOT NULL,
    `created_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`   TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_student_docs_uid` (`uid`),
    KEY `idx_student_docs` (`tenant_id`, `student_id`, `type`, `deleted_at`),
    KEY `idx_student_docs_file` (`tenant_id`, `file_id`),
    CONSTRAINT `fk_student_docs_student`
        FOREIGN KEY (`tenant_id`, `student_id`) REFERENCES `students` (`tenant_id`, `id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_student_docs_file`
        FOREIGN KEY (`tenant_id`, `file_id`) REFERENCES `file_storage` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
