<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ExpenseCategorySeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $cats = ['raw_material' => 'Raw material', 'gas' => 'Gas', 'rent' => 'Rent', 'salary' => 'Salary',
            'electricity' => 'Electricity', 'repairs' => 'Repairs', 'packaging' => 'Packaging', 'other' => 'Other'];

        foreach ($cats as $code => $name) {
            // tenant_id NULL = system default (NULLs never collide in the unique key, so check first)
            DB::table('expense_categories')->updateOrInsert(
                ['tenant_id' => null, 'code' => $code],
                ['name' => $name, 'created_at' => $now, 'updated_at' => $now],
            );
        }
    }
}
