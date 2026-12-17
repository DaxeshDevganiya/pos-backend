<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/** @extends Factory<User> */
class UserFactory extends Factory
{
    protected $model = User::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'name' => fake()->name(),
            'phone' => '9'.fake()->unique()->numerify('#########'),
            'role' => UserRole::Cashier,
            'pin_hash' => Hash::make('1234'),
        ];
    }

    public function role(UserRole $role): static
    {
        return $this->state(['role' => $role]);
    }
}
