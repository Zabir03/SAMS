-- 029_create_class_streams.sql
-- Which streams a class offers. Class 8-10 will have no rows here.
-- Both FKs are composite: a class in School A cannot be linked to a stream
-- in School B, even if the application code is wrong.

CREATE TABLE `class_streams` (
    `id`         INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `tenant_id`  BIGINT UNSIGNED NOT NULL,
    `class_id`   INT UNSIGNED    NOT NULL,
    `stream_id`  INT UNSIGNED    NOT NULL,
    `is_active`  TINYINT(1)      NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_class_stream` (`tenant_id`, `class_id`, `stream_id`),
    KEY `idx_class_streams_stream` (`tenant_id`, `stream_id`),
    CONSTRAINT `fk_class_streams_class`
        FOREIGN KEY (`tenant_id`, `class_id`) REFERENCES `classes` (`tenant_id`, `id`) ON DELETE CASCADE,
    CONSTRAINT `fk_class_streams_stream`
        FOREIGN KEY (`tenant_id`, `stream_id`) REFERENCES `streams` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
