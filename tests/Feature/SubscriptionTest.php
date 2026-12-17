<?php

namespace Tests\Feature;

use App\Contracts\PaymentGateway;
use App\Enums\SubscriptionStatus;
use App\Models\ActivityLog;
use App\Models\Feature;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Models\TenantAddon;
use App\Models\User;
use App\Services\Billing\FakeGateway;
use App\Services\Billing\SubscriptionService;
use App\Services\Entitlements;
use Illuminate\Support\Facades\Cache;
use Tests\RefreshDatabaseFast;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class SubscriptionTest extends TestCase
{
    use MakesTenants;
    use RefreshDatabaseFast;

    private FakeGateway $gw;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seedPlans();
        $this->gw = app(PaymentGateway::class);
    }

    private function sub(Tenant $t): Subscription
    {
        return Subscription::withoutGlobalScopes()->where('tenant_id', $t->id)->latest('id')->firstOrFail();
    }

    private function startTrial(string $token, string $plan = 'pro'): void
    {
        $this->withToken($token)->postJson('/api/v1/subscription/trial', ['plan' => $plan, 'billing_cycle' => 'monthly'])->assertCreated();
    }

    private function events(): array
    {
        return ActivityLog::pluck('event')->all();
    }

    public function test_trial_unlocks_paid_features_and_can_only_be_used_once(): void
    {
        [$t, , $token] = $this->makeTenant('free');
        $ent = app(Entitlements::class);
        $this->assertFalse($ent->allows($t, 'loyalty'));

        $this->withToken($token)->postJson('/api/v1/subscription/trial', ['plan' => 'pro'])->assertCreated()
            ->assertJsonPath('data.status', 'trial')->assertJsonPath('data.plan', 'pro')
            ->assertJsonPath('data.autopay_status', 'active')->assertJsonPath('data.trial_days_left', 29);

        $this->assertTrue($ent->allows($t, 'loyalty'), 'trial counts as its trial plan');
        $this->assertSame(30, (int) round(now()->diffInDays($this->sub($t)->trial_ends_at, true)));
        foreach (['plan.autopay_mandate_created', 'plan.trial_started', 'plan.changed'] as $e) {
            $this->assertContains($e, $this->events());
        }

        $this->withToken($token)->postJson('/api/v1/subscription/trial', ['plan' => 'pro'])
            ->assertStatus(409)->assertJsonPath('error.code', 'trial_used');
        $this->withToken($token)->postJson('/api/v1/subscription/trial', ['plan' => 'free'])->assertStatus(422)->assertJsonPath('error.code', 'trial_unavailable');
        $this->withToken($token)->getJson('/api/v1/subscription')->assertOk()->assertJsonPath('data.status', 'trial');
    }

    public function test_trial_end_charges_and_activates_the_plan(): void
    {
        [$t, , $token] = $this->makeTenant('free');
        $this->startTrial($token);

        $this->travel(29)->days();
        $this->assertSame(0, app(SubscriptionService::class)->processDue()['charged'], 'not due yet');

        $this->travel(2)->days();
        $this->assertSame(['charged' => 1, 'failed' => 0, 'past_due' => 0, 'expired' => 0], app(SubscriptionService::class)->processDue());

        $sub = $this->sub($t);
        $this->assertSame(SubscriptionStatus::Active, $sub->status);
        $this->assertTrue($sub->current_period_end->isAfter(now()->addDays(27)));
        $payment = SubscriptionPayment::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(['299.00', '53.82', 'paid'], [$payment->amount, $payment->tax_amount, $payment->status->value]);
        $this->assertSame('352.82', $this->gw->charges[0]['amount'], 'plan + 18% GST');
        $this->assertContains('plan.payment_succeeded', $this->events());
        $this->assertContains('plan.activated', $this->events());

        $this->assertSame(0, app(SubscriptionService::class)->processDue()['charged'], 'idempotent until next period');
    }

    public function test_addons_are_added_to_the_charge(): void
    {
        [$t, , $token] = $this->makeTenant('free');
        TenantAddon::create([
            'tenant_id' => $t->id, 'feature_id' => Feature::where('key', 'gst_summary')->value('id'),
            'price' => 100, 'billing' => 'monthly', 'status' => 'active', 'starts_at' => now(),
        ]);
        $this->startTrial($token);
        $this->travel(31)->days();
        app(SubscriptionService::class)->processDue();

        $this->assertSame('399.00', SubscriptionPayment::withoutGlobalScopes()->firstOrFail()->amount);
    }

    public function test_failed_charges_retry_daily_then_past_due_then_expired_with_features_staying_on_until_then(): void
    {
        [$t, , $token] = $this->makeTenant('free');
        $ent = app(Entitlements::class);
        $svc = app(SubscriptionService::class);
        $this->startTrial($token);
        $this->gw->failNext('insufficient_funds', 4);

        $this->travel(31)->days();
        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $res = $svc->processDue();
            $this->assertSame(1, $res['failed'], "attempt {$attempt}");
            $this->assertSame($attempt === 4 ? 1 : 0, $res['past_due']);
            $this->assertSame(0, $svc->processDue()['failed'], 'no second try within 24h');
            $this->assertTrue($ent->allows($t, 'loyalty'), 'paid features stay on while retrying / past_due');
            $this->travel(25)->hours();
        }

        $this->assertSame(SubscriptionStatus::PastDue, $this->sub($t)->status);
        $this->assertContains('plan.past_due', $this->events());
        $this->assertContains('plan.payment_failed', $this->events());

        // Grace: 7 days after the last failed attempt, then expired and features lock (billing never does).
        $this->travel(7)->days();
        $this->assertSame(1, $svc->processDue()['expired']);
        $this->assertSame(SubscriptionStatus::Expired, $this->sub($t)->status);
        $this->assertFalse($ent->allows($t, 'loyalty'));
        $this->assertContains('plan.expired', $this->events());
        $this->withToken($token)->getJson('/api/v1/entitlements')->assertOk()->assertJsonPath('data.plan', 'free');
    }

    public function test_past_due_recovers_when_a_retry_succeeds(): void
    {
        [$t, , $token] = $this->makeTenant('free');
        $svc = app(SubscriptionService::class);
        $this->startTrial($token);
        $this->gw->failNext('card_declined', 4);
        $this->travel(31)->days();

        foreach (range(1, 4) as $_) {
            $svc->processDue();
            $this->travel(25)->hours();
        }
        $this->assertSame(SubscriptionStatus::PastDue, $this->sub($t)->status);

        $this->assertSame(1, $svc->processDue()['charged']);
        $this->assertSame(SubscriptionStatus::Active, $this->sub($t)->status);
    }

    public function test_subscribing_without_a_trial_charges_immediately_and_failure_changes_nothing(): void
    {
        [$t, , $token] = $this->makeTenant('free');
        $this->gw->failNext('card_declined');

        $this->withToken($token)->postJson('/api/v1/subscription/autopay', ['plan' => 'business', 'billing_cycle' => 'yearly'])
            ->assertStatus(402)->assertJsonPath('error.code', 'payment_failed')->assertJsonPath('error.details.reason', 'card_declined');
        $this->assertSame('free', $this->sub($t)->plan->code);
        $this->assertFalse(app(Entitlements::class)->allows($t, 'gst_summary'));

        $this->withToken($token)->postJson('/api/v1/subscription/autopay', ['plan' => 'business', 'billing_cycle' => 'yearly'])
            ->assertOk()->assertJsonPath('data.plan', 'business')->assertJsonPath('data.status', 'active');
        $this->assertTrue(app(Entitlements::class)->allows($t, 'gst_summary'));
        $this->assertSame('5898.82', $this->gw->charges[1]['amount'], '4999 + 18% GST');
        $this->assertTrue($this->sub($t)->current_period_end->isAfter(now()->addMonths(11)));
    }

    public function test_cancel_keeps_features_until_the_paid_period_ends(): void
    {
        [$t, , $token] = $this->makeTenant('free');
        $ent = app(Entitlements::class);
        $this->withToken($token)->postJson('/api/v1/subscription/autopay', ['plan' => 'pro'])->assertOk();
        $this->assertTrue($ent->allows($t, 'loyalty'));

        $this->withToken($token)->postJson('/api/v1/subscription/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertTrue($ent->allows($t, 'loyalty'));
        $this->assertNotEmpty($this->gw->revoked);
        $this->assertContains('plan.cancelled', $this->events());

        $this->travel(32)->days();
        $this->assertSame(0, app(SubscriptionService::class)->processDue()['charged'], 'cancelled plans are never charged');
        $this->assertFalse($ent->allows($t, 'loyalty'));
        $this->withToken($token)->postJson('/api/v1/subscription/cancel')->assertStatus(409);
    }

    public function test_autopay_can_be_revoked(): void
    {
        [$t, , $token] = $this->makeTenant('free');
        $this->startTrial($token);
        $this->withToken($token)->postJson('/api/v1/subscription/autopay', ['revoke' => true])->assertOk()->assertJsonPath('data.autopay_status', 'revoked');
        $this->assertNull($this->sub($t)->autopay_mandate_id);
        $this->assertContains('plan.autopay_mandate_revoked', $this->events());

        // No mandate: the trial-end charge fails instead of silently activating.
        $this->travel(31)->days();
        $this->assertSame(1, app(SubscriptionService::class)->processDue()['failed']);
    }

    public function test_only_the_owner_can_manage_the_subscription(): void
    {
        [$t] = $this->makeTenant('pro');
        $cashier = User::factory()->create(['tenant_id' => $t->id, 'role' => 'cashier']);
        $token = $cashier->createToken('t', ['user'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/subscription')->assertOk();
        foreach (['trial', 'autopay', 'cancel'] as $action) {
            $this->withToken($token)->postJson("/api/v1/subscription/{$action}", ['plan' => 'pro'])->assertStatus(403);
        }
    }

    public function test_webhooks_need_a_valid_signature_and_are_idempotent(): void
    {
        [$t, , $token] = $this->makeTenant('free');
        $this->startTrial($token);
        $mandate = $this->sub($t)->autopay_mandate_id;
        $send = fn (array $body, ?string $sig = null) => $this->call('POST', '/api/v1/webhooks/gateway', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_GATEWAY_SIGNATURE' => $sig ?? FakeGateway::sign(json_encode($body)),
        ], json_encode($body));

        $send(['event' => 'mandate.revoked', 'mandate_id' => $mandate], 'bad')->assertStatus(401)->assertJsonPath('error.code', 'invalid_signature');

        $send(['event' => 'mandate.revoked', 'mandate_id' => $mandate])->assertOk()->assertJsonPath('handled', true);
        $this->assertSame('revoked', $this->sub($t)->autopay_status->value);
        $send(['event' => 'mandate.revoked', 'mandate_id' => $mandate])->assertOk();
        $this->assertSame(1, collect($this->events())->filter(fn ($e) => $e === 'plan.autopay_mandate_revoked')->count() - 0, 'replay logs nothing new');

        $payment = SubscriptionPayment::create([
            'tenant_id' => $t->id, 'subscription_id' => $this->sub($t)->id, 'amount' => '299.00', 'status' => 'created',
            'gateway' => 'fake', 'gateway_payment_id' => 'pay_async_1', 'period_start' => now()->toDateString(), 'period_end' => now()->addMonth()->toDateString(),
        ]);
        $ok = ['event' => 'payment.succeeded', 'payment_id' => 'pay_async_1'];
        $send($ok)->assertOk()->assertJsonPath('handled', true);
        $send($ok)->assertOk();

        $this->assertSame('paid', $payment->fresh()->status->value);
        $this->assertSame(SubscriptionStatus::Active, $this->sub($t)->status);
        $this->assertSame(1, collect($this->events())->filter(fn ($e) => $e === 'plan.payment_succeeded')->count());
        $send(['event' => 'payment.succeeded', 'payment_id' => 'unknown'])->assertOk()->assertJsonPath('handled', false);
    }

    public function test_plans_endpoint_lists_prices_and_features(): void
    {
        [, , $token] = $this->makeTenant('free');
        $res = $this->withToken($token)->getJson('/api/v1/plans')->assertOk();
        $this->assertSame(['free', 'pro', 'business'], array_column($res->json('data'), 'code'));
        $res->assertJsonPath('data.1.features.loyalty', true)->assertJsonPath('data.0.features.loyalty', false)
            ->assertJsonPath('data.0.features.ai_menu_scan.limit', 3);
    }
}
