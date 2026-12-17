<?php

namespace Tests\Feature;

use App\Enums\FeatureChangeLogEntity;
use App\Enums\SubscriptionStatus;
use App\Exceptions\ApiException;
use App\Models\ActivityLog;
use App\Models\Feature;
use App\Models\FeatureChangeLog;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantAddon;
use App\Models\TenantFeatureOverride;
use App\Services\Entitlements;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\RefreshDatabaseFast;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class EntitlementsTest extends TestCase
{
    use MakesTenants;
    use RefreshDatabaseFast;

    private Entitlements $ent;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seedPlans();
        $this->ent = app(Entitlements::class);
    }

    private function feature(string $key): Feature
    {
        return Feature::where('key', $key)->firstOrFail();
    }

    private function override(Tenant $t, string $key, bool $enabled, array $extra = []): TenantFeatureOverride
    {
        return TenantFeatureOverride::create([
            'tenant_id' => $t->id, 'feature_id' => $this->feature($key)->id, 'enabled' => $enabled, 'reason' => 'promo',
        ] + $extra);
    }

    public function test_plan_decides_when_nothing_else_applies(): void
    {
        [$free] = $this->makeTenant('free');
        [$pro] = $this->makeTenant('pro');
        [$biz] = $this->makeTenant('business');

        $this->assertFalse($this->ent->allows($free, 'loyalty'));
        $this->assertTrue($this->ent->allows($pro, 'loyalty'));
        $this->assertFalse($this->ent->allows($pro, 'gst_summary'));
        $this->assertTrue($this->ent->allows($biz, 'gst_summary'));
        $this->assertFalse($this->ent->allows($pro, 'does_not_exist'));
        $this->assertSame(3, $this->ent->limit($free, 'ai_menu_scan'));
    }

    public function test_kill_switch_beats_override_and_plan(): void
    {
        [$pro] = $this->makeTenant('pro');
        $this->override($pro, 'loyalty', true);
        $this->assertTrue($this->ent->allows($pro, 'loyalty'));

        $this->feature('loyalty')->update(['is_active' => false]);

        $this->assertFalse($this->ent->allows($pro, 'loyalty'));
        $this->assertSame('kill_switch', $this->ent->all($pro)['features']['loyalty']['source']);
    }

    public function test_override_beats_plan_in_both_directions(): void
    {
        [$free] = $this->makeTenant('free');
        [$pro] = $this->makeTenant('pro');

        $this->override($free, 'loyalty', true);
        $this->override($pro, 'stock', false);

        $this->assertTrue($this->ent->allows($free, 'loyalty'));
        $this->assertFalse($this->ent->allows($pro, 'stock'));
        $this->assertTrue($this->ent->allows($pro, 'loyalty'));
    }

    public function test_expired_override_and_expired_addon_are_ignored(): void
    {
        [$free] = $this->makeTenant('free');
        $this->override($free, 'loyalty', true, ['expires_at' => now()->addHour()]);
        TenantAddon::create([
            'tenant_id' => $free->id, 'feature_id' => $this->feature('stock')->id, 'billing' => 'free',
            'status' => 'active', 'starts_at' => now()->subMonth(), 'ends_at' => now()->addDay(),
        ]);

        $this->assertTrue($this->ent->allows($free, 'loyalty'));
        $this->assertTrue($this->ent->allows($free, 'stock'));
        $this->assertSame('addon', $this->ent->all($free)['features']['stock']['source']);

        // Cache must not outlive the nearest expiry, so no manual flush is needed here.
        $this->travel(2)->hours();
        $this->assertFalse($this->ent->allows($free, 'loyalty'));
        $this->travel(2)->days();
        $this->assertFalse($this->ent->allows($free, 'stock'));
    }

    public function test_cache_is_cleared_on_any_change(): void
    {
        [$free] = $this->makeTenant('free');
        $this->assertFalse($this->ent->allows($free, 'loyalty'));
        $this->assertTrue(Cache::has("t:{$free->id}:ent"));

        $this->override($free, 'loyalty', true);
        $this->assertTrue($this->ent->allows($free, 'loyalty'), 'override change');

        // Plan-level change reaches every tenant
        $pf = PlanFeature::where('plan_id', Plan::where('code', 'free')->value('id'))->where('feature_id', $this->feature('qr_ordering')->id)->firstOrFail();
        $this->assertFalse($this->ent->allows($free, 'qr_ordering'));
        $pf->update(['enabled' => true]);
        $this->assertTrue($this->ent->allows($free, 'qr_ordering'), 'plan_feature change');

        // Subscription change
        Subscription::withoutGlobalScopes()->where('tenant_id', $free->id)->update(['status' => 'expired']);
        $this->ent->flush($free->id);
        $sub = Subscription::withoutGlobalScopes()->where('tenant_id', $free->id)->first();
        $sub->update(['plan_id' => Plan::where('code', 'business')->value('id'), 'status' => SubscriptionStatus::Active]);
        $this->assertTrue($this->ent->allows($free, 'gst_summary'), 'subscription change');
    }

    public function test_changes_are_written_to_feature_change_logs(): void
    {
        [$t] = $this->makeTenant('pro');
        $o = $this->override($t, 'stock', false);
        $o->update(['enabled' => true]);
        PlanFeature::first()->update(['limit_value' => 99]);

        $logs = FeatureChangeLog::orderBy('id')->get();
        $this->assertTrue($logs->contains(fn ($l) => $l->entity === FeatureChangeLogEntity::Override && $l->tenant_id === $t->id && $l->action->value === 'create'));
        $upd = $logs->first(fn ($l) => $l->entity === FeatureChangeLogEntity::Override && $l->action->value === 'update');
        $this->assertSame(['enabled' => 1], array_map('intval', $upd->after_json));
        $this->assertSame(['enabled' => 0], array_map('intval', $upd->before_json));
        $this->assertTrue($logs->contains(fn ($l) => $l->entity === FeatureChangeLogEntity::PlanFeature && $l->tenant_id === null));
        $this->assertTrue($logs->contains(fn ($l) => $l->entity === FeatureChangeLogEntity::Subscription));
    }

    public function test_feature_middleware_returns_402_feature_locked(): void
    {
        Route::middleware(['api', 'auth:sanctum', 'tenant', 'feature:loyalty'])->get('/api/_t/loyalty', fn () => ['ok' => true]);
        [, , $freeToken] = $this->makeTenant('free');
        [, , $proToken] = $this->makeTenant('pro');

        $this->withToken($freeToken)->getJson('/api/_t/loyalty')->assertStatus(402)
            ->assertJsonPath('error.code', 'feature_locked')->assertJsonPath('error.details.feature', 'loyalty');
        $this->withToken($proToken)->getJson('/api/_t/loyalty')->assertOk();
        $this->assertContains('feature.locked_tapped', ActivityLog::pluck('event')->all());
    }

    public function test_limit_features_count_usage_and_reset_each_period(): void
    {
        [$free] = $this->makeTenant('free');

        foreach (range(1, 3) as $i) {
            $this->ent->consume($free, 'ai_menu_scan');
        }
        $this->assertSame(3, $this->ent->used($free, 'ai_menu_scan'));

        try {
            $this->ent->consume($free, 'ai_menu_scan');
            $this->fail('expected limit_reached');
        } catch (ApiException $e) {
            $this->assertSame('limit_reached', $e->errorCode);
            $this->assertSame(402, $e->getStatusCode());
        }
        $this->assertSame(3, $this->ent->used($free, 'ai_menu_scan'), 'a refused call is not counted');

        $this->travel(32)->days();
        $this->assertSame(0, $this->ent->used($free, 'ai_menu_scan'));
        $this->ent->consume($free, 'ai_menu_scan');

        $this->expectException(ApiException::class);
        $this->ent->consume($free, 'whatsapp_msgs');   // disabled on Free
    }

    public function test_override_can_raise_a_limit_and_null_means_unlimited(): void
    {
        [$free] = $this->makeTenant('free');
        $this->override($free, 'ai_menu_scan', true, ['limit_value' => 10]);
        $this->assertSame(10, $this->ent->limit($free, 'ai_menu_scan'));
        TenantFeatureOverride::first()->update(['limit_value' => null]);
        $this->assertNull($this->ent->limit($free, 'ai_menu_scan'));
        $this->ent->assertCapacity($free, 'ai_menu_scan', 1000);
        $this->assertTrue(true);
    }

    public function test_staff_limit_is_enforced_by_plan(): void
    {
        [, , $freeToken] = $this->makeTenant('free');
        [, , $proToken] = $this->makeTenant('pro');
        $staff = ['name' => 'Asha', 'role' => 'cashier', 'pin' => '4321'];

        $this->withToken($freeToken)->postJson('/api/v1/staff', $staff)->assertStatus(402)->assertJsonPath('error.code', 'limit_reached');
        $this->withToken($proToken)->postJson('/api/v1/staff', $staff)->assertCreated();
    }

    public function test_billing_endpoints_keep_working_on_an_expired_plan(): void
    {
        [$t, , $token] = $this->makeTenant('pro', SubscriptionStatus::Expired);

        $this->assertFalse($this->ent->allows($t, 'loyalty'));
        $res = $this->withToken($token)->getJson('/api/v1/entitlements')->assertOk();
        $res->assertJsonPath('data.plan', 'free')->assertJsonPath('data.features.loyalty.enabled', false);
        // Core device flows are not feature-gated, so a locked cafe can still bill.
        $this->withToken($token)->postJson('/api/v1/devices/register', ['device_uuid' => (string) Str::uuid()])->assertCreated();
    }

    public function test_entitlements_endpoint_reports_limits_and_usage(): void
    {
        [$t, , $token] = $this->makeTenant('free');
        $this->ent->consume($t, 'ai_menu_scan');

        $this->withToken($token)->getJson('/api/v1/entitlements')->assertOk()
            ->assertJsonPath('data.features.ai_menu_scan.limit', 3)
            ->assertJsonPath('data.features.ai_menu_scan.used', 1)
            ->assertJsonPath('data.features.ai_menu_scan.remaining', 2)
            ->assertJsonPath('data.features.staff_users.used', 1)
            ->assertJsonPath('data.features.loyalty.enabled', false);
    }

    public function test_tenants_do_not_share_entitlements_or_usage(): void
    {
        [$a] = $this->makeTenant('free');
        [$b] = $this->makeTenant('free');
        $this->override($a, 'loyalty', true);
        $this->ent->consume($a, 'ai_menu_scan', 3);

        $this->assertFalse($this->ent->allows($b, 'loyalty'));
        $this->assertSame(0, $this->ent->used($b, 'ai_menu_scan'));
    }
}
