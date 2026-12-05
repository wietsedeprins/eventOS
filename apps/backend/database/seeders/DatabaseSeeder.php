<?php

namespace Database\Seeders;

use EventOS\Modules\Billing\Models\Plan;
use EventOS\Modules\Identity\Authorization\RoleSynchronizer;
use Illuminate\Database\Seeder;

/** Reference data required in every environment (idempotent). */
class DatabaseSeeder extends Seeder
{
    public function run(RoleSynchronizer $roles): void
    {
        $roles->sync();

        $plans = [
            ['key' => 'starter', 'name' => 'Starter', 'price_monthly' => 0, 'trial_days' => 30, 'is_default' => true, 'sort_order' => 10,
                'limits' => ['max_events' => 2, 'max_members' => 5, 'max_terminals' => 5],
                'modules' => ['pos', 'cashless', 'experience'], 'transaction_fee_bps' => 200],
            ['key' => 'pro', 'name' => 'Pro', 'price_monthly' => 14900, 'trial_days' => 0, 'is_default' => false, 'sort_order' => 20,
                'limits' => ['max_events' => 20, 'max_members' => 50, 'max_terminals' => 50],
                'modules' => ['pos', 'cashless', 'offline', 'experience', 'push', 'white_label'], 'transaction_fee_bps' => 100],
            ['key' => 'enterprise', 'name' => 'Enterprise', 'price_monthly' => 0, 'trial_days' => 0, 'is_default' => false, 'sort_order' => 30,
                'limits' => [],
                'modules' => ['pos', 'cashless', 'offline', 'experience', 'push', 'white_label', 'branded_app'], 'transaction_fee_bps' => 50],
        ];

        foreach ($plans as $plan) {
            Plan::query()->firstOrCreate(['key' => $plan['key']], $plan + ['currency' => 'EUR', 'is_active' => true]);
        }
    }
}
