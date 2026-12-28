-- 067_create_audit_logs.sql
--
-- APPEND-ONLY BY DATABASE PRIVILEGE, NOT BY CONVENTION.
-- The application MySQL user is granted INSERT and SELECT on this table only -
-- no UPDATE, no DELETE. An attacker who reaches the application cannot erase
-- their own trail. Archival runs under the separate migration user.
--
-- No FK to users: a deleted user must not take their audit trail with them.
-- actor_email is denormalised for the same reason - the log must remain
-- readable after the account is gone.

CREATE TABLE `audit_logs` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid`            CHAR(26)        NOT NULL,
    `tenant_id`      BIGINT UNSIGNED NULL,
    `user_id`        BIGINT UNSIGNED NULL,
    `actor_email`    VARCHAR(191)    NULL COMMENT 'Denormalised - survives user deletion',
    `actor_role`     VARCHAR(40)     NULL,
    `impersonator_id` BIGINT UNSIGNED NULL COMMENT 'Set when a Super Admin acted as another user',

    `action`         VARCHAR(80)     NOT NULL COMMENT 'student.created, attendance.corrected, subscription.suspended',
    `entity_type`    VARCHAR(60)     NULL,
    `entity_id`      BIGINT UNSIGNED NULL,
    `entity_uid`     CHAR(26)        NULL,
    `description`    VARCHAR(500)    NULL,

    `old_values`     JSON            NULL COMMENT 'Sensitive fields redacted before storage',
    `new_values`     JSON            NULL,

    `severity`       ENUM('info','notice','warning','critical') NOT NULL DEFAULT 'info'
                     COMMENT 'critical is reserved for tenant-isolation violations and privilege changes',
    `ip_address`     VARBINARY(16)   NULL,
    `user_agent`     VARCHAR(255)    NULL,
    `request_id`     CHAR(26)        NULL COMMENT 'Correlates with api_logs and the application log',
    `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_audit_uid` (`uid`),
    KEY `idx_audit_tenant_time` (`tenant_id`, `created_at`),
    KEY `idx_audit_entity`      (`tenant_id`, `entity_type`, `entity_id`),
    KEY `idx_audit_user`        (`tenant_id`, `user_id`, `created_at`),
    KEY `idx_audit_action`      (`tenant_id`, `action`, `created_at`),
    KEY `idx_audit_severity`    (`severity`, `created_at`) COMMENT 'Critical-event alerting',
    KEY `idx_audit_request`     (`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
