-- 027_create_classes.sql
-- Classes 8-12. Deliberately NOT tied to an academic year: a class is a
-- structural concept that persists across years. The YEAR lives on the
-- enrolment, the timetable and the attendance session.

CREATE TABLE `classes` (
    `id`             INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `uid`            CHAR(26)        NOT NULL,
    `tenant_id`      BIGINT UNSIGNED NOT NULL,
    `name`           VARCHAR(50)     NOT NULL COMMENT 'Class 8, Class 11',
    `short_name`     VARCHAR(20)     NULL COMMENT 'VIII, XI',
    `numeric_level`  TINYINT UNSIGNED NOT NULL COMMENT '8..12; drives promotion order',
    `has_streams`    TINYINT(1)      NOT NULL DEFAULT 0 COMMENT '1 for classes 11 and 12',
    `description`    VARCHAR(255)    NULL,
    `display_order`  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active`      TINYINT(1)      NOT NULL DEFAULT 1,
    `created_by`     BIGINT UNSIGNED NULL,
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at`     TIMESTAMP       NULL,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_classes_uid`         (`uid`),
    UNIQUE KEY `uq_classes_tenant_name` (`tenant_id`, `name`),
    UNIQUE KEY `uq_classes_tenant_id`   (`tenant_id`, `id`),
    KEY `idx_classes_tenant_active` (`tenant_id`, `is_active`, `display_order`),
    KEY `idx_classes_level`         (`tenant_id`, `numeric_level`),
    CONSTRAINT `fk_classes_tenant`
        FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
