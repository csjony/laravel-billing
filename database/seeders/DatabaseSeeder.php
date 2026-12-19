<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            ['code' => 'starter-monthly', 'name' => 'Starter', 'price_cents' => 900, 'interval' => 'month'],
            ['code' => 'pro-monthly', 'name' => 'Pro', 'price_cents' => 2900, 'interval' => 'month'],
            ['code' => 'pro-yearly', 'name' => 'Pro (yearly)', 'price_cents' => 29000, 'interval' => 'year'],
        ];

        foreach ($plans as $plan) {
            Plan::updateOrCreate(['code' => $plan['code']], $plan + ['currency' => 'USD', 'active' => true]);
        }
    }
}
