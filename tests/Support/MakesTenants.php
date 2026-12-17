<?php

namespace Tests\Support;

use App\Enums\SubscriptionStatus;
use App\Models\Outlet;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\FeatureSeeder;
use Database\Seeders\PlanFeatureSeeder;
use Database\Seeders\PlanSeeder;

trait MakesTenants
{
    protected function seedPlans(): void
    {
        $this->seed([PlanSeeder::class, FeatureSeeder::class, PlanFeatureSeeder::class]);
    }

    /** @return array{0: Tenant, 1: User, 2: string} tenant, owner, owner token */
    protected function makeTenant(string $plan = 'free', SubscriptionStatus $status = SubscriptionStatus::Active): array
    {
        $tenant = Tenant::factory()->create();
        Outlet::factory()->create(['tenant_id' => $tenant->id, 'code' => 'A1']);
        $owner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'owner']);
        Subscription::create([
            'tenant_id' => $tenant->id, 'plan_id' => Plan::where('code', $plan)->value('id'),
            'status' => $status, 'current_period_start' => now(),
        ]);

        return [$tenant, $owner, $owner->createToken('t', ['user'])->plainTextToken];
    }
}
