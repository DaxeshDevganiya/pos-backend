<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $plans = [
            ['code' => 'free', 'name' => 'Free', 'price_monthly' => 0, 'price_yearly' => 0, 'trial_days' => 0, 'sort' => 1],
            ['code' => 'pro', 'name' => 'Pro', 'price_monthly' => 299, 'price_yearly' => 2999, 'trial_days' => 30, 'sort' => 2],
            ['code' => 'business', 'name' => 'Business', 'price_monthly' => 499, 'price_yearly' => 4999, 'trial_days' => 30, 'sort' => 3],
        ];
        DB::table('plans')->upsert(
            array_map(fn ($p) => $p + ['is_active' => 1, 'created_at' => $now, 'updated_at' => $now], $plans),
            ['code'],
            ['name', 'price_monthly', 'price_yearly', 'trial_days', 'sort', 'updated_at'],
        );
    }
}
