<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PlanFeatureSeeder extends Seeder
{
    private const PRO = ['loyalty', 'stock', 'qr_ordering', 'monthly_tabs', 'theft_alerts', 'supplier_dues', 'monthly_pnl'];

    private const BUSINESS_ONLY = ['multi_outlet', 'gst_summary', 'ca_access', 'ca_export'];

    /** limit features: plan => [enabled, limit] (null = unlimited) */
    private const LIMITS = [
        'ai_menu_scan' => ['free' => [1, 3], 'pro' => [1, 20], 'business' => [1, 50]],
        'staff_users' => ['free' => [1, 1], 'pro' => [1, 5], 'business' => [1, null]],
        'whatsapp_msgs' => ['free' => [0, 0], 'pro' => [1, 500], 'business' => [1, 2000]],
    ];

    public function run(): void
    {
        $plans = DB::table('plans')->pluck('id', 'code');
        $features = DB::table('features')->pluck('id', 'key');
        $now = now();
        $rows = [];

        foreach (array_keys(FeatureSeeder::FEATURES) as $key) {
            foreach ($plans as $code => $planId) {
                if (isset(self::LIMITS[$key])) {
                    [$enabled, $limit] = self::LIMITS[$key][$code];
                } else {
                    $enabled = (int) match (true) {
                        in_array($key, self::PRO, true) => $code !== 'free',
                        default => $code === 'business',
                    };
                    $limit = null;
                }
                $rows[] = ['plan_id' => $planId, 'feature_id' => $features[$key], 'enabled' => $enabled,
                    'limit_value' => $limit, 'created_at' => $now, 'updated_at' => $now];
            }
        }

        DB::table('plan_features')->upsert($rows, ['plan_id', 'feature_id'], ['enabled', 'limit_value', 'updated_at']);
    }
}
