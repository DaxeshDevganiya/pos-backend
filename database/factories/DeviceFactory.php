<?php

namespace Database\Factories;

use App\Models\Device;
use App\Models\Outlet;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Device> */
class DeviceFactory extends Factory
{
    protected $model = Device::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'outlet_id' => fn (array $a) => Outlet::factory()->create(['tenant_id' => $a['tenant_id']])->id,
            'device_code' => 'D'.fake()->unique()->numberBetween(1, 9999),
            'device_uuid' => (string) Str::uuid(),
        ];
    }
}
