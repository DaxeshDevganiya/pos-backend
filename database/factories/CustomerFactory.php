<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Customer> */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'client_uuid' => (string) Str::uuid7(),
            'name' => fake()->name(),
            'phone' => '9'.fake()->unique()->numerify('#########'),
        ];
    }
}
