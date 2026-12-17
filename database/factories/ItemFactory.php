<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\Item;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Item> */
class ItemFactory extends Factory
{
    protected $model = Item::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'client_uuid' => (string) Str::uuid7(),
            'category_id' => fn (array $a) => Category::factory()->create(['tenant_id' => $a['tenant_id']])->id,
            'name' => fake()->words(2, true),
            'price' => fake()->numberBetween(10, 300),
        ];
    }
}
