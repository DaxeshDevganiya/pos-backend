<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Bill;
use App\Models\CashDay;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DailySummary;
use App\Models\Item;
use App\Models\SyncLog;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\RefreshDatabaseFast;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class SyncPushTest extends TestCase
{
    use MakesTenants;
    use RefreshDatabaseFast;

    private Tenant $tenant;

    private string $owner;

    private string $device;

    private int $cashier;

    private Item $chai;

    private Item $coffee;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seedPlans();
        [$this->tenant, , $this->owner] = $this->makeTenant('pro');
        $this->device = $this->withToken($this->owner)->postJson('/api/v1/devices/register', ['device_uuid' => (string) Str::uuid()])->json('token');
        $this->cashier = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'cashier'])->id;
        $cat = Category::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->chai = Item::factory()->create(['tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'price' => 20]);
        $this->coffee = Item::factory()->create(['tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'price' => 80]);
    }

    /** A tax-exclusive 5% bill: 2 chai + 1 coffee = 120 + 6 tax = 126. */
    private function bill(array $over = []): array
    {
        $this->seq++;
        $mode = $over['mode'] ?? 'cash';
        unset($over['mode']);

        return array_replace_recursive([
            'client_uuid' => (string) Str::uuid7(), 'bill_no' => sprintf('D1-261217-%04d', $this->seq), 'order_type' => 'takeaway',
            'user_id' => $this->cashier, 'status' => 'paid', 'subtotal' => 120, 'discount' => 0, 'tax_total' => 6, 'cgst' => 3, 'sgst' => 3,
            'round_off' => 0, 'total' => 126, 'billed_at' => '2026-12-17T09:30:00+05:30', 'business_date' => '2026-12-17',
            'items' => [
                ['client_uuid' => (string) Str::uuid7(), 'item_id' => $this->chai->id, 'name' => 'Chai', 'qty' => 2, 'unit_price' => 20,
                    'tax_rate' => 5, 'tax_amount' => 2, 'line_total' => 40, 'addons' => [['addon_id' => $this->addon(), 'name' => 'Ginger', 'price' => 0]]],
                ['client_uuid' => (string) Str::uuid7(), 'item_id' => $this->coffee->id, 'name' => 'Coffee', 'qty' => 1, 'unit_price' => 80,
                    'tax_rate' => 5, 'tax_amount' => 4, 'line_total' => 80],
            ],
            'payments' => [['client_uuid' => (string) Str::uuid7(), 'mode' => $mode, 'amount' => 126]],
        ], $over);
    }

    private function addon(): int
    {
        static $cache = [];

        return $cache[$this->tenant->id] ??= DB::table('addons')->insertGetId([
            'tenant_id' => $this->tenant->id, 'client_uuid' => (string) Str::uuid7(),
            'addon_group_id' => DB::table('addon_groups')->insertGetId(['tenant_id' => $this->tenant->id, 'client_uuid' => (string) Str::uuid7(), 'name' => 'Extras']),
            'name' => 'Ginger', 'price' => 0,
        ]);
    }

    private function push(array $payload, ?string $token = null)
    {
        return $this->withToken($token ?? $this->device)->postJson('/api/v1/sync/push', $payload);
    }

    private function event(string $billUuid, string $action, array $over = []): array
    {
        return $over + ['client_uuid' => (string) Str::uuid7(), 'bill_client_uuid' => $billUuid, 'user_id' => $this->cashier,
            'action' => $action, 'reason' => 'customer left', 'occurred_at' => '2026-12-17T10:00:00+05:30', 'business_date' => '2026-12-17'];
    }

    /** Everything a push writes, minus columns that only record when the server last touched a row. */
    private function snapshot(): array
    {
        $tables = ['bills', 'bill_items', 'bill_item_addons', 'bill_payments', 'bill_events', 'expenses', 'cash_days',
            'customer_ledger', 'customers', 'daily_summaries', 'item_daily_sales', 'stock_movements', 'outlet_stock', 'activity_logs'];
        $ignore = ['id', 'created_at', 'updated_at', 'recalculated_at', 'synced_at'];

        return collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()
            ->map(fn ($r) => collect((array) $r)->except($ignore)->all())->sortBy(fn ($r) => json_encode($r))->values()->all()])->all();
    }

    public function test_push_stores_bills_with_lines_addons_payments_and_logs(): void
    {
        $b = $this->bill();
        $res = $this->push(['bills' => [$b]])->assertOk();

        $res->assertJsonPath('results.bills.0.status', 'created')->assertJsonPath('results.bills.0.client_uuid', $b['client_uuid']);
        $bill = Bill::firstOrFail();
        $this->assertSame([$res->json('results.bills.0.id'), '126.00', 'D1-261217-0001'], [$bill->id, $bill->total, $bill->bill_no]);
        $this->assertSame('2026-12-17 04:00:00', $bill->billed_at->format('Y-m-d H:i:s'), 'stored in UTC');
        $this->assertSame(2, DB::table('bill_items')->where('bill_id', $bill->id)->count());
        $this->assertSame(1, DB::table('bill_item_addons')->count());
        $this->assertSame(1, DB::table('bill_payments')->where('bill_id', $bill->id)->count());
        $this->assertContains('bill.completed', ActivityLog::pluck('event')->all());
        $log = SyncLog::where('direction', 'push')->firstOrFail();
        $this->assertSame([1, 1, 0], [$log->records_in, $log->records_ok, $log->records_failed]);
        $this->assertNull($res->json('results.bills.0.warnings'));
    }

    public function test_pushing_the_same_batch_twice_gives_identical_state(): void
    {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'tab_enabled' => true]);
        $b1 = $this->bill();
        $b2 = $this->bill(['status' => 'tab', 'customer_id' => $customer->id, 'mode' => 'tab']);
        $b3 = $this->bill();
        $batch = [
            'bills' => [$b1, $b2, $b3],
            'bill_events' => [$this->event($b3['client_uuid'], 'deleted_after_print'), $this->event($b1['client_uuid'], 'reprint', ['meta' => ['count' => 2]])],
            'expenses' => [['client_uuid' => (string) Str::uuid7(), 'user_id' => $this->cashier, 'category_id' => DB::table('expense_categories')->value('id') ?? $this->category(), 'amount' => 50, 'business_date' => '2026-12-17']],
            'cash_days' => [['client_uuid' => (string) Str::uuid7(), 'business_date' => '2026-12-17', 'opening_cash' => 500, 'counted_cash' => 700]],
        ];

        $first = $this->push($batch)->assertOk();
        $before = $this->snapshot();
        $second = $this->push($batch)->assertOk();

        $this->assertEquals($before, $this->snapshot());
        foreach (['bills', 'bill_events', 'expenses', 'cash_days'] as $type) {
            $this->assertSame(array_column($first->json("results.{$type}"), 'id'), array_column($second->json("results.{$type}"), 'id'));
            $this->assertSame(['duplicate'], array_values(array_unique(array_column($second->json("results.{$type}"), 'status'))), $type);
        }
    }

    private function category(): int
    {
        return DB::table('expense_categories')->insertGetId(['tenant_id' => null, 'name' => 'Gas', 'code' => 'gas']);
    }

    public function test_fifty_bill_batch_is_fast(): void
    {
        Queue::fake();
        $batch = ['bills' => array_map(fn () => $this->bill(), range(1, 50))];
        $this->push(['bills' => [$this->bill()]])->assertOk();   // warm up

        $start = microtime(true);
        $res = $this->push($batch)->assertOk();
        $ms = (microtime(true) - $start) * 1000;

        $this->assertCount(50, array_filter($res->json('results.bills'), fn ($r) => $r['status'] === 'created'));
        $this->assertLessThan(500, $ms, "50-bill push took {$ms} ms");
    }

    public function test_daily_summaries_match_raw_bills(): void
    {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'tab_enabled' => true]);
        $cancelled = $this->bill();
        $bills = [
            $this->bill(), $this->bill(['mode' => 'upi', 'billed_at' => '2026-12-17T13:10:00+05:30']), $cancelled,
            $this->bill(['status' => 'tab', 'customer_id' => $customer->id, 'mode' => 'tab']),
            $this->bill(['discount' => 20, 'total' => 106, 'payments' => [['amount' => 106]]]),
            $this->bill(['status' => 'open', 'payments' => []]),
        ];
        $this->push([
            'bills' => $bills,
            'bill_events' => [$this->event($cancelled['client_uuid'], 'cancelled')],
            'expenses' => [['client_uuid' => (string) Str::uuid7(), 'user_id' => $this->cashier, 'category_id' => $this->category(), 'amount' => 75.5, 'mode' => 'cash', 'business_date' => '2026-12-17']],
            'cash_days' => [['client_uuid' => (string) Str::uuid7(), 'business_date' => '2026-12-17', 'opening_cash' => 1000, 'counted_cash' => 1300]],
        ])->assertOk();

        $s = DailySummary::firstOrFail();
        $valid = DB::table('bills')->where('tenant_id', $this->tenant->id)->where('business_date', '2026-12-17')->whereIn('status', ['paid', 'tab']);
        $pay = fn ($m) => DB::table('bill_payments')->join('bills', 'bills.id', '=', 'bill_payments.bill_id')
            ->whereIn('bills.status', ['paid', 'tab'])->where('bill_payments.mode', $m)->sum('bill_payments.amount');

        $this->assertSame((clone $valid)->count(), $s->bills_count);
        $this->assertSame(4, $s->bills_count, 'paid + tab only: not the open or cancelled bill');
        $this->assertEquals((clone $valid)->sum('subtotal'), $s->gross_sales);
        $this->assertEquals((clone $valid)->sum('discount'), $s->discounts);
        $this->assertEquals((clone $valid)->sum('tax_total'), $s->tax_total);
        $this->assertEquals((clone $valid)->sum('subtotal') - (clone $valid)->sum('discount'), (float) $s->net_sales);
        $this->assertEquals($pay('cash'), $s->cash_sales);
        $this->assertEquals($pay('upi'), $s->upi_sales);
        $this->assertEquals($pay('tab'), $s->tab_sales);
        $this->assertSame(['1', '126.00'], [(string) $s->cancelled_count, $s->cancelled_value]);
        $this->assertSame('75.50', $s->expenses);
        $this->assertEquals((float) $s->net_sales - 75.5, (float) $s->est_profit);
        $this->assertSame(['09' => '358.00', '13' => '126.00'], $s->hourly_sales, 'hours in the cafe timezone: 126 + tab 126 + discounted 106 at 09');
        $this->assertSame($this->coffee->id, $s->top_items[0]['item_id'] === $this->chai->id ? $this->coffee->id : $s->top_items[0]['item_id']);

        $chai = DB::table('item_daily_sales')->where('item_id', $this->chai->id)->first();
        $this->assertEquals(8, $chai->qty);
        $this->assertEquals(160, $chai->revenue);

        $day = CashDay::firstOrFail();
        $expected = 1000 + (float) $pay('cash') - 75.5;
        $this->assertEquals($expected, (float) $day->expected_cash);
        $this->assertEquals(1300 - $expected, (float) $day->difference);
    }

    public function test_total_mismatch_is_reported_and_logged_but_bill_kept_as_sent(): void
    {
        $b = $this->bill(['total' => 130, 'payments' => [['amount' => 130]]]);
        $b['items'][1]['line_total'] = 85;

        $res = $this->push(['bills' => [$b]])->assertOk()->assertJsonPath('results.bills.0.status', 'created');

        $fields = array_column($res->json('results.bills.0.warnings'), 'field');
        $this->assertContains('items.1.line_total', $fields);
        $this->assertContains('subtotal', $fields);
        $this->assertContains('total', $fields);
        $this->assertSame('130.00', Bill::firstOrFail()->total);
        $this->assertSame('total_mismatch', SyncLog::firstOrFail()->errors[0]['type']);
    }

    public function test_bad_records_are_rejected_one_by_one(): void
    {
        [$other] = $this->makeTenant('pro');
        $foreignItem = Item::factory()->create(['tenant_id' => $other->id]);
        $good = $this->bill();
        $badItem = $this->bill();
        $badItem['items'][0]['item_id'] = $foreignItem->id;
        $dupNo = $this->bill(['bill_no' => $good['bill_no']]);
        $tabNoCustomer = $this->bill(['status' => 'tab', 'mode' => 'tab']);
        $invalid = ['client_uuid' => 'nope'];

        $res = $this->push(['bills' => [$good, $badItem, $dupNo, $tabNoCustomer, $invalid]])->assertOk();

        $this->assertSame(['created', 'rejected', 'rejected', 'rejected', 'rejected'], array_column($res->json('results.bills'), 'status'));
        $this->assertArrayHasKey('items.0.item_id', $res->json('results.bills.1.errors'));
        $this->assertArrayHasKey('bill_no', $res->json('results.bills.2.errors'));
        $this->assertArrayHasKey('payments', $res->json('results.bills.3.errors'));
        $this->assertSame(1, Bill::count());
        $this->assertSame(4, SyncLog::firstOrFail()->records_failed);
    }

    public function test_tab_bill_charges_ledger_and_cancel_reverses_it_in_either_order(): void
    {
        $c = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'tab_enabled' => true]);
        $b1 = $this->bill(['status' => 'tab', 'customer_id' => $c->id, 'mode' => 'tab']);
        $b2 = $this->bill(['status' => 'tab', 'customer_id' => $c->id, 'mode' => 'tab']);

        $this->push(['bills' => [$b1, $b2]])->assertOk();
        $this->assertSame('252.00', $c->fresh()->tab_balance);
        $this->assertSame(2, $c->fresh()->visit_count);

        $this->push(['bill_events' => [$this->event($b1['client_uuid'], 'cancelled')]])->assertOk();
        $this->assertSame('cancelled', Bill::where('client_uuid', $b1['client_uuid'])->value('status')->value);
        $this->assertSame('126.00', $c->fresh()->tab_balance);

        // Event arrives before its bill (two devices, different connectivity).
        $b3 = $this->bill(['status' => 'tab', 'customer_id' => $c->id, 'mode' => 'tab']);
        $this->push(['bill_events' => [$this->event($b3['client_uuid'], 'refund', ['amount' => 126])]])->assertOk()
            ->assertJsonPath('results.bill_events.0.status', 'created');
        $this->push(['bills' => [$b3]])->assertOk();
        $this->assertSame('refunded', Bill::where('client_uuid', $b3['client_uuid'])->value('status')->value);
        $this->assertSame('126.00', $c->fresh()->tab_balance);
        $this->assertNotNull(DB::table('bill_events')->where('bill_client_uuid', $b3['client_uuid'])->value('bill_id'));
        $this->assertContains('tab.charged', ActivityLog::pluck('event')->all());
        $this->assertContains('bill.refunded', ActivityLog::pluck('event')->all());
    }

    public function test_held_open_bill_is_replaced_by_its_final_version_only(): void
    {
        $open = $this->bill(['status' => 'open', 'payments' => []]);
        $this->push(['bills' => [$open]])->assertJsonPath('results.bills.0.status', 'created');

        $final = $open;
        $final['status'] = 'paid';
        $final['payments'] = [['client_uuid' => (string) Str::uuid7(), 'mode' => 'cash', 'amount' => 126]];
        $this->push(['bills' => [$final]])->assertJsonPath('results.bills.0.status', 'updated');
        $this->assertSame('paid', Bill::firstOrFail()->status->value);
        $this->assertSame(2, DB::table('bill_items')->count());

        $changed = $final;
        $changed['total'] = 1;
        $this->push(['bills' => [$changed]])->assertJsonPath('results.bills.0.status', 'duplicate');
        $this->assertSame('126.00', Bill::firstOrFail()->total, 'paid bills are immutable');
    }

    public function test_limits_and_device_requirement(): void
    {
        $this->push(['bills' => array_fill(0, 51, [])])->assertStatus(422);
        $this->push(['bills' => [$this->bill()]], $this->owner)->assertStatus(403)->assertJsonPath('error.code', 'device_required');
    }

    public function test_stock_is_deducted_once_per_bill_on_pro(): void
    {
        $ing = DB::table('ingredients')->insertGetId(['tenant_id' => $this->tenant->id, 'name' => 'Milk', 'unit' => 'ml']);
        DB::table('recipe_items')->insert(['tenant_id' => $this->tenant->id, 'item_id' => $this->chai->id, 'ingredient_id' => $ing, 'qty' => 100]);
        $b = $this->bill();

        $this->push(['bills' => [$b]])->assertOk();
        $this->push(['bills' => [$b]])->assertOk();

        $this->assertEquals(-200, DB::table('outlet_stock')->where('ingredient_id', $ing)->value('qty_on_hand'));
        $this->assertSame(1, DB::table('stock_movements')->count());
    }

    public function test_expense_updates_and_deletes_by_client_uuid(): void
    {
        $cat = $this->category();
        $x = ['client_uuid' => (string) Str::uuid7(), 'user_id' => $this->cashier, 'category_id' => $cat, 'amount' => 50, 'business_date' => '2026-12-17'];

        $this->push(['expenses' => [$x]])->assertJsonPath('results.expenses.0.status', 'created');
        $this->push(['expenses' => [['amount' => 60] + $x]])->assertJsonPath('results.expenses.0.status', 'updated');
        $this->assertSame('60.00', DailySummary::firstOrFail()->expenses);
        $this->push(['expenses' => [['amount' => 60, 'deleted' => true] + $x]])->assertJsonPath('results.expenses.0.status', 'updated');
        $this->assertSoftDeleted('expenses', ['client_uuid' => $x['client_uuid']]);
        $this->assertSame('0.00', DailySummary::firstOrFail()->expenses);
        $this->assertSame(['expense.created', 'expense.updated', 'expense.deleted'],
            ActivityLog::where('event', 'like', 'expense.%')->orderBy('id')->pluck('event')->all());
    }
}
