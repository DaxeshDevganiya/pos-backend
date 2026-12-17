<?php

namespace Database\Factories;

use App\Enums\BillOrderType;
use App\Enums\BillStatus;
use App\Models\Bill;
use App\Models\Device;
use App\Models\Tenant;
use App\Models\User;
use App\Support\BillNumber;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Bill> */
class BillFactory extends Factory
{
    protected $model = Bill::class;

    public function definition(): array
    {
        $date = now();

        return [
            'tenant_id' => Tenant::factory(),
            'device_id' => fn (array $a) => Device::factory()->create(['tenant_id' => $a['tenant_id']])->id,
            'outlet_id' => fn (array $a) => Device::withoutGlobalScopes()->find($a['device_id'])->outlet_id,
            'user_id' => fn (array $a) => User::factory()->create(['tenant_id' => $a['tenant_id']])->id,
            'client_uuid' => (string) Str::uuid7(),
            'bill_no' => fn () => BillNumber::make('D'.fake()->unique()->numberBetween(1, 99999), $date, fake()->numberBetween(1, 9999)),
            'order_type' => BillOrderType::Takeaway,
            'status' => BillStatus::Paid,
            'subtotal' => 100,
            'total' => 105,
            'tax_total' => 5,
            'billed_at' => $date,
            'business_date' => $date->toDateString(),
        ];
    }
}
