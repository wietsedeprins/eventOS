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
            ['key' => 'starter', 'name' => 'Starter', 'price_monthly' => 0, 'trial_days' => 30, 'is_default' => true,
                'limits' => ['max_events' => 2, 'max_members' => 5]],
            ['key' => 'pro', 'name' => 'Pro', 'price_monthly' => 14900, 'trial_days' => 0, 'is_default' => false,
                'limits' => ['max_events' => 20, 'max_members' => 50]],
            ['key' => 'enterprise', 'name' => 'Enterprise', 'price_monthly' => 0, 'trial_days' => 0, 'is_default' => false,
                'limits' => []],
        ];

        foreach ($plans as $plan) {
            Plan::query()->firstOrCreate(['key' => $plan['key']], $plan + ['currency' => 'EUR', 'is_active' => true]);
        }
    }
}
