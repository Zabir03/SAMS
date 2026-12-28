-- 074_create_cron_runs.sql
-- PLATFORM SCOPE. HEARTBEAT MONITORING.
--
-- Silent cron failure is the most common invisible production bug on shared
-- hosting: nothing errors, mail simply stops going out and nobody notices for a
-- week. A daily check alerts if any command has not completed within twice its
-- expected interval - which is only possible because every run lands here.

CREATE TABLE `cron_runs` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `command`        VARCHAR(80)     NOT NULL,
    `status`         ENUM('running','success','failed','skipped_locked') NOT NULL DEFAULT 'running',
    `started_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `finished_at`    TIMESTAMP       NULL,
    `duration_sec`   INT UNSIGNED    NULL,
    `exit_code`      SMALLINT        NULL,
    `items_processed` INT UNSIGNED   NOT NULL DEFAULT 0,
    `items_failed`   INT UNSIGNED    NOT NULL DEFAULT 0,
    `output_summary` VARCHAR(1000)   NULL,
    `error_message`  VARCHAR(1000)   NULL,
    `memory_peak_kb` INT UNSIGNED    NULL,
    `host`           VARCHAR(60)     NULL COMMENT 'Distinguishes workers once there is more than one server',

    PRIMARY KEY (`id`),
    KEY `idx_cron_command` (`command`, `started_at`),
    KEY `idx_cron_status`  (`status`, `started_at`),
    KEY `idx_cron_heartbeat` (`command`, `status`, `finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
