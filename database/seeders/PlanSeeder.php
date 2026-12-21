<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        foreach (self::plans() as $plan) {
            Plan::updateOrCreate(
                ['slug' => $plan['slug']],
                $plan
            );
        }
    }

    public static function plans(): array
    {
        return [
            [
                'slug' => 'free',
                'name' => 'Free',
                'price' => 0,
                'currency' => 'USD',
                'billing_interval' => 'none',
                'score_limit' => 1,
                'score_period' => 'lifetime',
                'trial_days' => 0,
                'scores_expire' => false,
                'scores_rollover' => false,
                'revenuecat_product_id' => null,
                'product_ids' => [],
                'features' => [
                    'score_limit' => 1,
                    'score_period' => 'lifetime',
                    'billing_interval' => 'none',
                    'trial_days' => 0,
                    'price' => 0,
                    'unused_scores_expire' => false,
                    'scores_rollover' => false,
                    'requires_subscription_after_use' => true,
                ],
                'is_active' => true,
            ],
            [
                'slug' => 'weekly',
                'name' => 'Weekly',
                'price' => 9.99,
                'currency' => 'USD',
                'billing_interval' => 'week',
                'score_limit' => 30,
                'score_period' => 'week',
                'trial_days' => 0,
                'scores_expire' => true,
                'scores_rollover' => false,
                'revenuecat_product_id' => 'weekly',
                'product_ids' => ['weekly', 'score_weekly', 'rackscore_weekly'],
                'features' => [
                    'score_limit' => 30,
                    'score_period' => 'week',
                    'billing_interval' => 'week',
                    'trial_days' => 0,
                    'price' => 9.99,
                    'unused_scores_expire' => true,
                    'scores_rollover' => false,
                    'scores_granted_after_trial' => false,
                ],
                'is_active' => true,
            ],
            [
                'slug' => 'monthly',
                'name' => 'Monthly',
                'price' => 24.99,
                'currency' => 'USD',
                'billing_interval' => 'month',
                'score_limit' => 120,
                'score_period' => 'month',
                'trial_days' => 3,
                'scores_expire' => true,
                'scores_rollover' => false,
                'revenuecat_product_id' => 'monthly',
                'product_ids' => ['monthly', 'score_monthly', 'rackscore_monthly'],
                'features' => [
                    'score_limit' => 120,
                    'score_period' => 'month',
                    'billing_interval' => 'month',
                    'trial_days' => 3,
                    'price' => 24.99,
                    'unused_scores_expire' => true,
                    'scores_rollover' => false,
                    'scores_granted_after_trial' => true,
                ],
                'is_active' => true,
            ],
            [
                'slug' => 'yearly',
                'name' => 'Yearly',
                'price' => 99.99,
                'currency' => 'USD',
                'billing_interval' => 'year',
                'score_limit' => 120,
                'score_period' => 'month',
                'trial_days' => 3,
                'scores_expire' => true,
                'scores_rollover' => false,
                'revenuecat_product_id' => 'yearly',
                'product_ids' => ['yearly', 'annual', 'score_yearly', 'rackscore_yearly'],
                'features' => [
                    'score_limit' => 120,
                    'score_period' => 'month',
                    'billing_interval' => 'year',
                    'billing_months' => 12,
                    'trial_days' => 3,
                    'price' => 99.99,
                    'unused_scores_expire' => true,
                    'scores_rollover' => false,
                    'allocate_all_upfront' => false,
                    'scores_granted_after_trial' => true,
                ],
                'is_active' => true,
            ],
        ];
    }
}
