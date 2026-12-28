<?php

declare(strict_types=1);

/**
 * Subscription plans and their limits (brief sections 28 and 29).
 *
 * Every limit is a ROW in plan_features, never a constant in a controller.
 * Changing "max students on the Monthly plan" is then a database update a
 * Super Admin can make from the UI, not a deploy.
 *
 * limit_value NULL = unlimited. 0 = disabled. 1 = enabled (boolean features).
 */
final class PlanSeeder extends Seeder
{
    public function name(): string
    {
        return 'Subscription plans';
    }

    /**
     * Prices from the brief. The Quarterly and Yearly figures work out to
     * roughly 11% and 30% off the monthly rate respectively.
     */
    private const PLANS = [
        'trial' => [
            'name' => 'Free Trial', 'price' => 0.00, 'cycle' => 'trial',
            'months' => 0, 'trial_days' => 14, 'grace_days' => 0,
            'public' => true, 'order' => 0,
            'description' => '14 days, no card required. Limited to 100 students.',
            'features' => [
                'max_students' => 100, 'max_faculty' => 15, 'max_admins' => 1,
                'max_classes' => 5, 'max_sections' => 10, 'max_storage_mb' => 512,
                'max_file_size_mb' => 10, 'max_academic_years' => 1,
                'feature_reports_advanced' => 0, 'feature_sms' => 0,
                'feature_api_access' => 0, 'feature_custom_branding' => 0,
                'feature_bulk_import' => 1,
            ],
        ],
        'monthly' => [
            'name' => 'Monthly', 'price' => 2999.00, 'cycle' => 'monthly',
            'months' => 1, 'trial_days' => 0, 'grace_days' => 7,
            'public' => true, 'order' => 1,
            'description' => 'Billed every month. Cancel any time.',
            'features' => [
                'max_students' => 1000, 'max_faculty' => 100, 'max_admins' => 3,
                'max_classes' => 20, 'max_sections' => 60, 'max_storage_mb' => 5120,
                'max_file_size_mb' => 25, 'max_academic_years' => 3,
                'feature_reports_advanced' => 1, 'feature_sms' => 0,
                'feature_api_access' => 0, 'feature_custom_branding' => 1,
                'feature_bulk_import' => 1,
            ],
        ],
        'quarterly' => [
            'name' => 'Quarterly', 'price' => 7999.00, 'cycle' => 'quarterly',
            'months' => 3, 'trial_days' => 0, 'grace_days' => 10,
            'public' => true, 'order' => 2,
            'description' => 'Billed every three months. Saves about 11%.',
            'features' => [
                'max_students' => 2000, 'max_faculty' => 200, 'max_admins' => 5,
                'max_classes' => 30, 'max_sections' => 120, 'max_storage_mb' => 15360,
                'max_file_size_mb' => 50, 'max_academic_years' => 5,
                'feature_reports_advanced' => 1, 'feature_sms' => 1,
                'feature_api_access' => 0, 'feature_custom_branding' => 1,
                'feature_bulk_import' => 1,
            ],
        ],
        'yearly' => [
            'name' => 'Yearly', 'price' => 24999.00, 'cycle' => 'yearly',
            'months' => 12, 'trial_days' => 0, 'grace_days' => 15,
            'public' => true, 'order' => 3,
            'description' => 'Billed annually. Saves about 30%.',
            'features' => [
                'max_students' => null, 'max_faculty' => null, 'max_admins' => 10,
                'max_classes' => null, 'max_sections' => null, 'max_storage_mb' => 51200,
                'max_file_size_mb' => 100, 'max_academic_years' => null,
                'feature_reports_advanced' => 1, 'feature_sms' => 1,
                'feature_api_access' => 1, 'feature_custom_branding' => 1,
                'feature_bulk_import' => 1,
            ],
        ],
    ];

    private const BOOLEAN_FEATURES = [
        'feature_reports_advanced', 'feature_sms', 'feature_api_access',
        'feature_custom_branding', 'feature_bulk_import',
    ];

    public function run(): void
    {
        foreach (self::PLANS as $slug => $plan) {
            $planId = $this->upsertPlan($slug, $plan);
            $this->syncFeatures($planId, $plan['features']);
        }

        $this->say(count(self::PLANS) . ' plans seeded with their limits', 'ok');
        $this->say('prices and limits are editable from the Super Admin UI — nothing is hard-coded');
    }

    private function upsertPlan(string $slug, array $plan): int
    {
        $existing = $this->scalar('SELECT id FROM subscription_plans WHERE slug = :slug', [':slug' => $slug]);

        $params = [
            ':name'        => $plan['name'],
            ':description' => $plan['description'],
            ':price'       => $plan['price'],
            ':cycle'       => $plan['cycle'],
            ':months'      => $plan['months'],
            ':trial_days'  => $plan['trial_days'],
            ':grace_days'  => $plan['grace_days'],
            ':is_public'   => $plan['public'] ? 1 : 0,
            ':order'       => $plan['order'],
        ];

        if ($existing !== null) {
            // Price is intentionally NOT updated on re-run. If an operator has
            // changed pricing in the UI, a seeder must not silently revert it.
            //
            // The parameter array is rebuilt WITHOUT :price rather than reusing
            // $params. With PDO::ATTR_EMULATE_PREPARES => false, passing a bound
            // parameter the statement does not use is a hard error (HY093), not
            // a silently ignored extra. Found by running the seeder three times.
            $updateParams = $params;
            unset($updateParams[':price']);

            $this->exec(
                'UPDATE subscription_plans
                    SET name = :name, description = :description, billing_cycle = :cycle,
                        cycle_months = :months, trial_days = :trial_days, grace_days = :grace_days,
                        is_public = :is_public, display_order = :order
                  WHERE id = :id',
                $updateParams + [':id' => (int) $existing]
            );

            return (int) $existing;
        }

        $this->exec(
            'INSERT INTO subscription_plans
                (uid, name, slug, description, price, currency, billing_cycle, cycle_months,
                 trial_days, grace_days, is_public, is_active, display_order)
             VALUES
                (:uid, :name, :slug, :description, :price, "INR", :cycle, :months,
                 :trial_days, :grace_days, :is_public, 1, :order)',
            $params + [':uid' => $this->uid(), ':slug' => $slug]
        );

        return (int) $this->db->lastInsertId();
    }

    private function syncFeatures(int $planId, array $features): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO plan_features (plan_id, feature_key, limit_value, value_type, label)
             VALUES (:plan_id, :key, :value, :type, :label)
             ON DUPLICATE KEY UPDATE limit_value = VALUES(limit_value), value_type = VALUES(value_type)'
        );

        foreach ($features as $key => $value) {
            $isBool = in_array($key, self::BOOLEAN_FEATURES, true);

            $stmt->execute([
                ':plan_id' => $planId,
                ':key'     => $key,
                ':value'   => $value,
                ':type'    => $isBool ? 'boolean' : 'number',
                ':label'   => $this->label($key, $value, $isBool),
            ]);
        }
    }

    private function label(string $key, ?int $value, bool $isBool): string
    {
        $name = ucfirst(str_replace(['max_', 'feature_', '_'], ['', '', ' '], $key));

        if ($isBool) {
            return $value ? $name . ' included' : $name . ' not included';
        }

        return $value === null ? 'Unlimited ' . strtolower($name) : $value . ' ' . strtolower($name);
    }
}
