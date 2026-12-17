<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DemoCafeSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        DB::table('admin_users')->updateOrInsert(['email' => 'admin@cafepos.test'], [
            'name' => 'Super Admin', 'password' => Hash::make('password'), 'role' => 'super_admin',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        if (DB::table('tenants')->where('phone', '9000000001')->exists()) {
            return;
        }

        DB::transaction(function () use ($now) {
            $tenantId = DB::table('tenants')->insertGetId([
                'name' => 'Demo Cafe', 'owner_name' => 'Demo Owner', 'phone' => '9000000001',
                'city' => 'Ahmedabad', 'state' => 'Gujarat', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $outletId = DB::table('outlets')->insertGetId([
                'tenant_id' => $tenantId, 'name' => 'Demo Cafe - Main', 'code' => 'A1',
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $staff = [['Demo Owner', '9000000001', 'owner', '1234'], ['Demo Cashier', '9000000002', 'cashier', '1111']];
            foreach ($staff as [$name, $phone, $role, $pin]) {
                DB::table('users')->insert([
                    'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'name' => $name, 'phone' => $phone,
                    'role' => $role, 'pin_hash' => Hash::make($pin), 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            DB::table('devices')->insert([
                'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'device_code' => 'D1',
                'device_uuid' => (string) Str::uuid(), 'created_at' => $now, 'updated_at' => $now,
            ]);

            $proId = DB::table('plans')->where('code', 'pro')->value('id');
            DB::table('subscriptions')->insert([
                'tenant_id' => $tenantId, 'plan_id' => $proId, 'status' => 'trial',
                'trial_ends_at' => $now->copy()->addDays(30), 'created_at' => $now, 'updated_at' => $now,
            ]);

            $taxId = DB::table('tax_rates')->insertGetId([
                'tenant_id' => $tenantId, 'name' => 'GST 5%', 'rate' => 5, 'is_default' => 1,
                'created_at' => $now, 'updated_at' => $now,
            ]);

            $menu = ['Beverages' => ['Masala Chai' => 20, 'Cold Coffee' => 80, 'Cutting Chai' => 10],
                'Snacks' => ['Veg Sandwich' => 60, 'Samosa' => 15, 'Maggi' => 50]];
            $sort = 0;
            foreach ($menu as $cat => $items) {
                $catId = DB::table('categories')->insertGetId([
                    'tenant_id' => $tenantId, 'client_uuid' => (string) Str::uuid7(), 'name' => $cat,
                    'sort' => ++$sort, 'tax_rate_id' => $taxId, 'created_at' => $now, 'updated_at' => $now,
                ]);
                foreach ($items as $name => $price) {
                    DB::table('items')->insert([
                        'tenant_id' => $tenantId, 'client_uuid' => (string) Str::uuid7(), 'category_id' => $catId,
                        'name' => $name, 'price' => $price, 'is_veg' => 1, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        });
    }
}
