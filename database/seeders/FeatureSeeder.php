<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class FeatureSeeder extends Seeder
{
    /** key => [name, type, limit_period] */
    public const FEATURES = [
        'loyalty' => ['Loyalty and WhatsApp offers', 'boolean', 'none'],
        'stock' => ['Stock tracking', 'boolean', 'none'],
        'qr_ordering' => ['QR table ordering', 'boolean', 'none'],
        'monthly_tabs' => ['Monthly tabs', 'boolean', 'none'],
        'theft_alerts' => ['Theft and leakage alerts', 'boolean', 'none'],
        'supplier_dues' => ['Supplier dues', 'boolean', 'none'],
        'monthly_pnl' => ['Monthly P&L', 'boolean', 'none'],
        'multi_outlet' => ['Multiple outlets', 'boolean', 'none'],
        'gst_summary' => ['GST summary', 'boolean', 'none'],
        'ca_access' => ['CA login', 'boolean', 'none'],
        'ca_export' => ['CA export', 'boolean', 'none'],
        'ai_menu_scan' => ['AI menu scan', 'limit', 'month'],
        'staff_users' => ['Staff users', 'limit', 'none'],
        'whatsapp_msgs' => ['WhatsApp messages', 'limit', 'month'],
    ];

    public function run(): void
    {
        $now = now();
        $rows = [];
        foreach (self::FEATURES as $key => [$name, $type, $period]) {
            $rows[] = ['key' => $key, 'name' => $name, 'type' => $type, 'limit_period' => $period,
                'is_active' => 1, 'created_at' => $now, 'updated_at' => $now];
        }
        DB::table('features')->upsert($rows, ['key'], ['name', 'type', 'limit_period', 'updated_at']);
    }
}
