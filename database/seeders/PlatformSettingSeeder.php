<?php

declare(strict_types=1);

/**
 * Platform-wide defaults, editable by the Super Admin.
 *
 * SECRETS DO NOT BELONG HERE. SMTP passwords, gateway keys and the JWT secret
 * live in .env only. This table holds operational toggles and non-sensitive
 * configuration — things an operator should be able to change without SSH.
 */
final class PlatformSettingSeeder extends Seeder
{
    public function name(): string
    {
        return 'Platform settings';
    }

    private const SETTINGS = [
        // key => [value, type, group, is_secret]
        'platform_name'              => ['SAMS', 'string', 'general', 0],
        'support_email'              => ['support@example.com', 'string', 'general', 0],
        'default_timezone'           => ['Asia/Kolkata', 'string', 'general', 0],
        'default_currency'           => ['INR', 'string', 'general', 0],
        'maintenance_mode'           => ['0', 'bool', 'general', 0],
        'maintenance_message'        => ['We are performing scheduled maintenance. Please try again shortly.', 'string', 'general', 0],

        'self_signup_enabled'        => ['0', 'bool', 'onboarding', 0],
        'require_admin_approval'     => ['1', 'bool', 'onboarding', 0],
        'default_trial_plan'         => ['trial', 'string', 'onboarding', 0],

        'password_min_length'        => ['10', 'int', 'security', 0],
        'password_min_length_admin'  => ['12', 'int', 'security', 0],
        'login_max_attempts'         => ['5', 'int', 'security', 0],
        'login_lockout_minutes'      => ['15', 'int', 'security', 0],
        'session_idle_minutes'       => ['120', 'int', 'security', 0],
        'force_2fa_super_admin'      => ['0', 'bool', 'security', 0],

        'attendance_cutoff_time'     => ['09:30', 'time', 'attendance', 0],
        'attendance_low_threshold'   => ['75', 'int', 'attendance', 0],
        'attendance_correction_days' => ['7', 'int', 'attendance', 0],
        'late_counts_as'             => ['1.00', 'float', 'attendance', 0],
        'half_day_counts_as'         => ['0.50', 'float', 'attendance', 0],

        'email_queue_batch'          => ['50', 'int', 'notification', 0],
        'email_max_attempts'         => ['5', 'int', 'notification', 0],
        'sms_enabled'                => ['0', 'bool', 'notification', 0],

        'report_sync_row_limit'      => ['5000', 'int', 'reports', 0],
        'report_file_ttl_hours'      => ['48', 'int', 'reports', 0],

        'backup_retention_daily'     => ['7', 'int', 'backup', 0],
        'backup_retention_weekly'    => ['4', 'int', 'backup', 0],
        'backup_retention_monthly'   => ['12', 'int', 'backup', 0],
        'backup_offsite_required'    => ['1', 'bool', 'backup', 0],

        'audit_retention_months'     => ['24', 'int', 'retention', 0],
        'api_log_retention_days'     => ['30', 'int', 'retention', 0],
        'api_log_sample_rate'        => ['10', 'int', 'retention', 0],
    ];

    public function run(): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO platform_settings (setting_key, setting_value, value_type, group_name, is_secret)
             VALUES (:key, :value, :type, :group, :secret)
             ON DUPLICATE KEY UPDATE value_type = VALUES(value_type), group_name = VALUES(group_name)'
        );

        // NOTE the ON DUPLICATE clause does NOT overwrite setting_value. Re-running
        // the seeder must never revert an operator's deliberate change.
        foreach (self::SETTINGS as $key => [$value, $type, $group, $secret]) {
            $stmt->execute([
                ':key'    => $key,
                ':value'  => $value,
                ':type'   => $type,
                ':group'  => $group,
                ':secret' => $secret,
            ]);
        }

        $this->say(count(self::SETTINGS) . ' platform settings seeded (existing values preserved)', 'ok');
    }
}
