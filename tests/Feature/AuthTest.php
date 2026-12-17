<?php

namespace Tests\Feature;

use App\Contracts\SmsSender;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Device;
use App\Models\Outlet;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\Sms\LogSmsSender;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\RefreshDatabaseFast;
use Tests\Support\CapturingSmsSender;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use MakesTenants;
    use RefreshDatabaseFast;

    private CapturingSmsSender $sms;

    /** @var array<int, string> */
    private array $logged = [];

    private array $secrets = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlans();
        Cache::flush();
        $this->sms = new CapturingSmsSender;
        $this->app->instance(SmsSender::class, $this->sms);
        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $this->logged[] = $e->message.json_encode($e->context));
    }

    private function signUp(string $phone = '9876543210', bool $pro = true): array
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => $phone])->assertOk();
        $code = $this->sms->lastCode();
        $this->secrets[] = $code;

        $res = $this->postJson('/api/v1/auth/verify', [
            'phone' => $phone, 'code' => $code, 'business_name' => 'Chai Point', 'owner_name' => 'Ravi', 'city' => 'Surat',
        ])->assertStatus(201);

        // Free allows only the owner; staff logins are a Pro feature, so most flows run on Pro.
        $pro && Subscription::withoutGlobalScopes()->where('tenant_id', Tenant::where('phone', $phone)->value('id'))
            ->update(['plan_id' => Plan::where('code', 'pro')->value('id')]);
        app(Entitlements::class)->flush((int) Tenant::where('phone', $phone)->value('id'));

        return $res->json();
    }

    private function registerDevice(string $ownerToken): array
    {
        return $this->withToken($ownerToken)->postJson('/api/v1/devices/register', [
            'device_uuid' => (string) Str::uuid(), 'model' => 'Redmi 12', 'app_version' => '1.0.0',
        ])->assertCreated()->json();
    }

    private function addStaff(string $ownerToken, array $over = []): int
    {
        return $this->withToken($ownerToken)->postJson('/api/v1/staff', $over + [
            'name' => 'Asha', 'role' => 'cashier', 'pin' => '4321', 'phone' => '9000011111',
        ])->assertCreated()->json('data.id');
    }

    public function test_sign_up_creates_tenant_outlet_owner_and_free_subscription(): void
    {
        $r = $this->signUp(pro: false);

        $tenant = Tenant::where('phone', '9876543210')->firstOrFail();
        $this->assertTrue($r['is_new']);
        $this->assertSame('A1', Outlet::withoutGlobalScopes()->where('tenant_id', $tenant->id)->value('code'));
        $this->assertSame(UserRole::Owner, User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->first()->role);
        $this->assertSame('free', Subscription::withoutGlobalScopes()->where('tenant_id', $tenant->id)->first()->plan->code);
        $events = ActivityLog::where('tenant_id', $tenant->id)->pluck('event')->all();
        $this->assertContains('tenant.created', $events);
        $this->assertContains('outlet.created', $events);
        $this->assertContains('auth.otp_verified', $events);

        // Second login for the same phone is a login, not a sign-up.
        $this->postJson('/api/v1/auth/otp', ['phone' => '+91 98765 43210'])->assertOk();
        $this->postJson('/api/v1/auth/verify', ['phone' => '9876543210', 'code' => $this->sms->lastCode()])
            ->assertOk()->assertJsonPath('is_new', false);
        $this->assertSame(1, Tenant::count());
    }

    public function test_wrong_otp_is_rejected_and_burned_after_five_attempts(): void
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => '9876543210'])->assertOk();
        $good = $this->sms->lastCode();
        $bad = $good === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/verify', ['phone' => '9876543210', 'code' => $bad, 'business_name' => 'X', 'owner_name' => 'Y'])
                ->assertStatus(422)->assertJsonPath('error.code', 'otp_invalid');
        }
        $this->postJson('/api/v1/auth/verify', ['phone' => '9876543210', 'code' => $good, 'business_name' => 'X', 'owner_name' => 'Y'])
            ->assertStatus(422);
        $this->assertSame(0, Tenant::count());
    }

    public function test_otp_requests_are_rate_limited_per_phone(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/otp', ['phone' => '9876543210'])->assertOk();
        }
        $this->postJson('/api/v1/auth/otp', ['phone' => '9876543210'])->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');
    }

    public function test_device_registration_pin_login_and_tenant_binding(): void
    {
        $owner = $this->signUp()['token'];
        $this->addStaff($owner);
        $dev = $this->registerDevice($owner);

        $this->assertSame('D1', $dev['device']['device_code']);
        $device = Device::withoutGlobalScopes()->findOrFail($dev['device']['id']);
        $this->assertSame(Tenant::first()->id, $device->tenant_id);

        $roster = $this->withToken($dev['token'])->getJson('/api/v1/devices/staff')->assertOk()->json('data');
        $asha = collect($roster)->firstWhere('name', 'Asha');
        $this->assertNotNull($asha);

        $login = $this->withToken($dev['token'])->postJson('/api/v1/auth/pin', ['user_id' => $asha['id'], 'pin' => '4321'])->assertOk();
        $this->assertSame($device->id, $login->json('device_id'));

        // The device token cannot do owner things; the cashier token cannot register devices.
        $this->withToken($dev['token'])->getJson('/api/v1/staff')->assertStatus(403);
        $this->withToken($login->json('token'))->postJson('/api/v1/devices/register', ['device_uuid' => (string) Str::uuid()])
            ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');

        $this->withToken($login->json('token'))->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertContains('auth.logout', ActivityLog::pluck('event')->all());
        $this->assertContains('device.registered', ActivityLog::pluck('event')->all());
    }

    public function test_five_wrong_pins_lock_the_staff_member_for_five_minutes(): void
    {
        $owner = $this->signUp()['token'];
        $id = $this->addStaff($owner);
        $dev = $this->registerDevice($owner)['token'];

        for ($i = 1; $i <= 4; $i++) {
            $this->withToken($dev)->postJson('/api/v1/auth/pin', ['user_id' => $id, 'pin' => '0000'])
                ->assertStatus(422)->assertJsonPath('error.code', 'pin_invalid');
        }
        $this->withToken($dev)->postJson('/api/v1/auth/pin', ['user_id' => $id, 'pin' => '0000'])
            ->assertStatus(423)->assertJsonPath('error.code', 'pin_locked');
        // Even the right PIN is refused while locked.
        $this->withToken($dev)->postJson('/api/v1/auth/pin', ['user_id' => $id, 'pin' => '4321'])->assertStatus(423);

        $this->travel(301)->seconds();
        $this->withToken($dev)->postJson('/api/v1/auth/pin', ['user_id' => $id, 'pin' => '4321'])->assertOk();
        $this->assertContains('auth.pin_locked', ActivityLog::pluck('event')->all());
    }

    public function test_staff_crud_is_owner_only_and_tenant_isolated(): void
    {
        $a = $this->signUp('9876543210')['token'];
        $b = $this->signUp('9123456789')['token'];
        $id = $this->addStaff($a);

        $this->withToken($b)->getJson("/api/v1/staff/{$id}")->assertNotFound();
        $this->withToken($b)->patchJson("/api/v1/staff/{$id}", ['name' => 'Hacked'])->assertNotFound();
        $this->assertCount(1, $this->withToken($b)->getJson('/api/v1/staff')->json('data'));

        $this->withToken($a)->patchJson("/api/v1/staff/{$id}", ['pin' => '9999', 'role' => 'manager'])->assertOk()->assertJsonMissing(['pin_hash']);
        $this->withToken($a)->postJson('/api/v1/staff', ['name' => 'Bad', 'role' => 'owner', 'pin' => '1234'])->assertStatus(422);
        $this->withToken($a)->postJson('/api/v1/staff', ['name' => 'Bad', 'role' => 'cashier', 'pin' => '12'])->assertStatus(422);
        $this->withToken($a)->deleteJson("/api/v1/staff/{$id}")->assertOk();
        $this->assertFalse(User::withoutGlobalScopes()->find($id)->is_active);

        $events = ActivityLog::pluck('event')->all();
        foreach (['staff.created', 'staff.updated', 'staff.pin_changed', 'staff.deactivated'] as $e) {
            $this->assertContains($e, $events);
        }
    }

    public function test_revoked_device_and_unauthenticated_requests_are_rejected(): void
    {
        $owner = $this->signUp()['token'];
        $dev = $this->registerDevice($owner);

        $this->flushHeaders();
        $this->getJson('/api/v1/devices')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
        $this->withToken($owner)->deleteJson('/api/v1/devices/'.$dev['device']['id'])->assertOk();
        $this->assertSame(0, Device::withoutGlobalScopes()->find($dev['device']['id'])->tokens()->count());
        $this->withToken($dev['token'])->getJson('/api/v1/devices/staff')->assertStatus(401);
    }

    public function test_no_otp_or_pin_in_logs(): void
    {
        $owner = $this->signUp()['token'];
        $id = $this->addStaff($owner);
        $dev = $this->registerDevice($owner)['token'];
        $this->withToken($dev)->postJson('/api/v1/auth/pin', ['user_id' => $id, 'pin' => '4321'])->assertOk();
        $this->withToken($dev)->postJson('/api/v1/auth/pin', ['user_id' => $id, 'pin' => '7777'])->assertStatus(422);

        (new LogSmsSender)->send('9876543210', 'Your Cafe POS code is 424242.');
        $this->secrets[] = '424242';

        $dump = json_encode(ActivityLog::all()->toArray()).implode('', $this->logged);
        foreach ([...$this->secrets, '4321', '7777'] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
        $this->assertNotEmpty($this->logged);
    }
}
