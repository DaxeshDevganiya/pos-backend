<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppProvider;
use App\Jobs\CheckUnsyncedDevices;
use App\Jobs\EvaluateLeakageRules;
use App\Jobs\RetryFailedWhatsApp;
use App\Jobs\SendDailyReminders;
use App\Jobs\SendNightlySummaries;
use App\Jobs\SendTabStatements;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Outlet;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\WhatsApp\LogWhatsAppProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\RefreshDatabaseFast;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Phase 9: alert engine, WhatsApp channel and scheduled jobs. */
class AlertsTest extends TestCase
{
    use MakesTenants;
    use RefreshDatabaseFast;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('local');
        $this->seedPlans();
    }

    private function events(): array
    {
        return ActivityLog::orderBy('id')->pluck('event')->all();
    }

    /** Inserts a bill event and runs the rules on it. */
    private function event(Tenant $tenant, User $user, string $action, ?float $amount = null, ?Bill $bill = null): void
    {
        $outlet = (int) Outlet::where('tenant_id', $tenant->id)->value('id');
        $bill ??= Bill::factory()->create(['tenant_id' => $tenant->id, 'outlet_id' => $outlet, 'user_id' => $user->id, 'subtotal' => 500]);
        $id = DB::table('bill_events')->insertGetId([
            'tenant_id' => $tenant->id, 'outlet_id' => $outlet, 'client_uuid' => (string) Str::uuid(), 'bill_id' => $bill->id,
            'bill_client_uuid' => $bill->client_uuid, 'user_id' => $user->id, 'action' => $action, 'amount' => $amount,
            'occurred_at' => now(), 'business_date' => now()->toDateString(), 'created_at' => now(),
        ]);
        EvaluateLeakageRules::dispatch($tenant->id, [$id]);
    }

    public function test_delete_after_print_raises_critical_alert_and_whatsapp(): void
    {
        [$tenant, $owner] = $this->makeTenant('pro');
        $this->event($tenant, $owner, 'deleted_after_print', 240);
        $this->event($tenant, $owner, 'reprint');

        $alert = Alert::sole();
        $this->assertSame('critical', $alert->getRawOriginal('severity'));
        $this->assertTrue((bool) $alert->sent_whatsapp);
        $message = WhatsappMessage::sole();
        $this->assertSame(['alert_critical', 'sent', $tenant->phone], [$message->template, $message->getRawOriginal('status'), $message->to_phone]);
        $this->assertSame(['alert.raised', 'alert.sent'], array_values(array_intersect($this->events(), ['alert.raised', 'alert.sent'])));
    }

    public function test_free_plan_gets_no_leakage_alerts_or_alert_api(): void
    {
        [$tenant, $owner, $token] = $this->makeTenant('free');
        $this->event($tenant, $owner, 'deleted_after_print', 240);

        $this->assertSame(0, Alert::count());
        $this->withToken($token)->getJson('/api/v1/alerts')->assertStatus(402);
    }

    public function test_thresholds_follow_tenant_rules(): void
    {
        [$tenant, $owner, $token] = $this->makeTenant('pro');
        $this->event($tenant, $owner, 'discount', 150);   // 30% of 500 > 20%
        $this->event($tenant, $owner, 'discount', 50);    // 10%, ₹50: fine
        $this->assertSame(1, Alert::where('type', 'excess_discount')->count());

        $this->withToken($token)->putJson('/api/v1/alert-rules/excess_cancellations', ['config' => ['max_per_day' => 1]])
            ->assertOk()->assertJsonPath('data.config.max_per_day', 1);
        $this->event($tenant, $owner, 'cancelled');
        $this->event($tenant, $owner, 'cancelled');
        $this->event($tenant, $owner, 'cancelled');
        $this->assertSame(1, Alert::where('type', 'excess_cancellations')->count());

        $this->withToken($token)->putJson('/api/v1/alert-rules/price_override', ['is_active' => false])->assertOk();
        $this->event($tenant, $owner, 'price_override');
        $this->assertSame(0, Alert::where('type', 'price_override')->count());
        $this->withToken($token)->putJson('/api/v1/alert-rules/nope', [])->assertUnprocessable();
        $this->assertContains('alert.rule_changed', $this->events());

        $id = Alert::value('id');
        $this->withToken($token)->postJson("/api/v1/alerts/{$id}/acknowledge")->assertOk();
        $this->withToken($token)->getJson('/api/v1/alerts?open=1')->assertJsonCount(1, 'data');
        $this->assertContains('alert.acknowledged', $this->events());
    }

    public function test_failed_whatsapp_is_retried(): void
    {
        [$tenant, $owner] = $this->makeTenant('pro');
        $this->app->instance(WhatsAppProvider::class, new class implements WhatsAppProvider
        {
            public function send(string $toPhone, string $template, array $payload): string
            {
                throw new RuntimeException('provider down');
            }
        });
        $this->event($tenant, $owner, 'deleted_after_print', 99);
        $this->assertSame(['failed', 1], [WhatsappMessage::value('status')->value, WhatsappMessage::value('attempts')]);

        $this->app->forgetInstance(WhatsAppProvider::class);
        $this->app->bind(WhatsAppProvider::class, LogWhatsAppProvider::class);
        RetryFailedWhatsApp::dispatch();
        $this->assertSame(['sent', 2], [WhatsappMessage::value('status')->value, WhatsappMessage::value('attempts')]);
        $this->assertContains('job.whatsapp_retry', $this->events());
    }

    public function test_nightly_summary_sends_once_per_day(): void
    {
        $this->makeTenant('pro');
        $this->makeTenant('free');   // whatsapp_msgs limit 0: nothing queued

        SendNightlySummaries::dispatch(true);
        SendNightlySummaries::dispatch(true);

        $this->assertSame(1, WhatsappMessage::where('template', 'nightly_summary')->count());
        $this->assertSame(1, ActivityLog::where('event', 'summary.nightly_sent')->count());
    }

    public function test_tab_statement_pdf_unsynced_device_and_reminders(): void
    {
        [$tenant] = $this->makeTenant('pro');
        $customer = Customer::factory()->create(['tenant_id' => $tenant->id, 'tab_enabled' => true, 'whatsapp_opt_in' => true, 'tab_balance' => 300]);
        DB::table('customer_ledger')->insert(['tenant_id' => $tenant->id, 'customer_id' => $customer->id, 'type' => 'charge', 'amount' => 300,
            'entry_date' => now()->subMonthNoOverflow()->startOfMonth()->toDateString()]);

        SendTabStatements::dispatch();
        SendTabStatements::dispatch();
        $this->assertSame(1, WhatsappMessage::where('template', 'tab_statement')->count());
        Storage::disk('local')->assertExists(WhatsappMessage::where('template', 'tab_statement')->value('payload')['pdf']);

        Device::factory()->create(['tenant_id' => $tenant->id, 'outlet_id' => Outlet::value('id'), 'last_sync_at' => now()->subHours(30)]);
        Device::factory()->create(['tenant_id' => $tenant->id, 'outlet_id' => Outlet::value('id'), 'last_sync_at' => now()->subHours(2)]);
        CheckUnsyncedDevices::dispatch();
        $this->assertSame(1, Alert::where('type', 'unsynced_device')->count());

        DB::table('subscriptions')->where('tenant_id', $tenant->id)->update(['status' => 'trial', 'trial_ends_at' => now()->addDays(2)]);
        DB::table('customers')->where('id', $customer->id)->update(['created_at' => now()->subDays(40)]);
        SendDailyReminders::dispatch();
        SendDailyReminders::dispatch();
        $this->assertSame(1, WhatsappMessage::where('template', 'trial_ending')->count());
        $this->assertSame(1, Alert::where('type', 'tab_overdue')->count());
        $this->assertContains('job.reminders', $this->events());
        $this->assertContains('tab.statement_sent', $this->events());
    }

    public function test_schedule_matches_spec(): void
    {
        $events = collect(app(Schedule::class)->events())->mapWithKeys(fn ($e) => [($e->description ?: $e->command) => $e->expression]);
        $expected = [
            'App\Jobs\RetryFailedWhatsApp' => '*/5 * * * *', 'App\Jobs\CheckUnsyncedDevices' => '*/15 * * * *',
            'App\Jobs\SendNightlySummaries' => '0 * * * *', 'App\Jobs\RecalculateYesterday' => '0 2 * * *',
            'App\Jobs\CleanupMenuPhotos' => '0 3 * * *', 'App\Jobs\SendTabStatements' => '0 9 1 * *', 'App\Jobs\SendDailyReminders' => '0 10 * * *',
        ];
        foreach ($expected as $job => $cron) {
            $this->assertSame($cron, $events[$job] ?? null, $job);
        }
    }
}
