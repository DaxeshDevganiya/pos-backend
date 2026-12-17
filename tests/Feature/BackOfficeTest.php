<?php

namespace Tests\Feature;

use App\Jobs\DeductStock;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\Outlet;
use App\Models\User;
use App\Services\LoyaltyService;
use App\Support\TenantClock;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\RefreshDatabaseFast;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Phase 8: customers, tabs, loyalty, expenses, suppliers, stock and day close. */
class BackOfficeTest extends TestCase
{
    use MakesTenants;
    use RefreshDatabaseFast;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seedPlans();
        $this->seed(ExpenseCategorySeeder::class);
    }

    private function events(): array
    {
        return ActivityLog::orderBy('id')->pluck('event')->all();
    }

    private function category(string $code = 'raw_material'): int
    {
        return (int) DB::table('expense_categories')->whereNull('tenant_id')->where('code', $code)->value('id');
    }

    public function test_pro_features_are_locked_on_free(): void
    {
        [, , $token] = $this->makeTenant('free');
        $api = $this->withToken($token);

        $id = $api->postJson('/api/v1/customers', ['name' => 'Ravi', 'phone' => '9876543210'])->assertCreated()->json('data.id');
        $api->patchJson("/api/v1/customers/{$id}", ['tab_enabled' => true])->assertStatus(402);
        $api->getJson('/api/v1/stock')->assertStatus(402)->assertJsonPath('error.code', 'feature_locked');
        $api->getJson('/api/v1/suppliers')->assertStatus(402);
        $api->getJson('/api/v1/loyalty-rules')->assertStatus(402);
        $api->postJson('/api/v1/expenses', ['category_id' => $this->category(), 'amount' => 100, 'mode' => 'credit'])->assertStatus(402);
        $api->postJson('/api/v1/expenses', ['category_id' => $this->category('gas'), 'amount' => 950])->assertCreated();
    }

    public function test_customer_tab_payment_reduces_balance(): void
    {
        [$tenant, , $token] = $this->makeTenant('pro');
        $api = $this->withToken($token);

        $id = $api->postJson('/api/v1/customers', ['name' => 'Office', 'phone' => '9876543210', 'tab_enabled' => true, 'credit_limit' => 2000])
            ->assertCreated()->json('data.id');
        $api->postJson('/api/v1/customers', ['phone' => '9876543210'])->assertUnprocessable();
        DB::table('customer_ledger')->insert(['tenant_id' => $tenant->id, 'customer_id' => $id, 'type' => 'charge', 'amount' => 500, 'entry_date' => now()->toDateString()]);

        $api->postJson("/api/v1/customers/{$id}/tab-payments", ['amount' => 200, 'mode' => 'upi'])->assertCreated()->assertJsonPath('data.balance', '300.00');
        $this->assertContains('tab.enabled', $this->events());
        $this->assertContains('tab.payment_recorded', $this->events());
    }

    public function test_loyalty_earns_once_and_redeems(): void
    {
        [$tenant, $owner, $token] = $this->makeTenant('pro');
        $api = $this->withToken($token);
        $api->postJson('/api/v1/loyalty-rules', ['type' => 'points_per_rupee', 'config' => ['rupees_per_point' => 10]])->assertCreated();
        $customer = Customer::factory()->create(['tenant_id' => $tenant->id]);
        $bill = Bill::factory()->create(['tenant_id' => $tenant->id, 'outlet_id' => Outlet::value('id'), 'user_id' => $owner->id, 'customer_id' => $customer->id, 'status' => 'paid', 'total' => 250]);

        $loyalty = app(LoyaltyService::class);
        $loyalty->earnForBills($tenant->id, [(object) ['id' => $bill->id, 'customer_id' => $customer->id, 'total' => '250.00', 'status' => 'paid']]);
        $loyalty->earnForBills($tenant->id, [(object) ['id' => $bill->id, 'customer_id' => $customer->id, 'total' => '250.00', 'status' => 'paid']]);

        $api->getJson("/api/v1/customers/{$customer->id}/loyalty")->assertOk()->assertJsonPath('data.points', 25);
        $api->postJson("/api/v1/customers/{$customer->id}/loyalty/redeem", ['points' => 30])->assertUnprocessable()->assertJsonPath('error.code', 'insufficient_points');
        $api->postJson("/api/v1/customers/{$customer->id}/loyalty/redeem", ['points' => 20])->assertOk()->assertJsonPath('data.points', 5);
    }

    public function test_credit_expense_creates_supplier_due_and_payments_settle_it(): void
    {
        [, , $token] = $this->makeTenant('pro');
        $api = $this->withToken($token);
        $supplier = $api->postJson('/api/v1/suppliers', ['name' => 'Milk Dairy', 'payment_terms_days' => 7])->assertCreated()->json('data.id');

        $api->postJson('/api/v1/expenses', ['category_id' => $this->category(), 'amount' => 1000, 'mode' => 'credit'])->assertUnprocessable();
        $api->postJson('/api/v1/expenses', ['category_id' => $this->category(), 'amount' => 1000, 'mode' => 'credit', 'supplier_id' => $supplier])->assertCreated();
        $api->postJson("/api/v1/suppliers/{$supplier}/bills", ['bill_date' => now()->toDateString(), 'amount' => 500])->assertCreated();

        $api->postJson("/api/v1/suppliers/{$supplier}/payments", ['amount' => 2000, 'mode' => 'cash'])->assertUnprocessable()->assertJsonPath('error.code', 'overpayment');
        $api->postJson("/api/v1/suppliers/{$supplier}/payments", ['amount' => 1200, 'mode' => 'upi'])->assertCreated()->assertJsonPath('data.balance_due', '300.00');
        $api->deleteJson("/api/v1/suppliers/{$supplier}")->assertStatus(409);
        $this->assertSame(1, DB::table('supplier_bills')->where('status', 'paid')->count());
        $this->assertContains('supplier.payment_recorded', $this->events());
    }

    public function test_stock_moves_recipes_and_bill_deduction_with_reversal(): void
    {
        [$tenant, $owner, $token] = $this->makeTenant('pro');
        $api = $this->withToken($token);
        $milk = $api->postJson('/api/v1/ingredients', ['name' => 'Milk', 'unit' => 'ml', 'reorder_level' => 500])->assertCreated()->json('data.id');
        $cat = $api->postJson('/api/v1/menu/categories', ['name' => 'Tea'])->json('data.id');
        $item = $api->postJson('/api/v1/menu/items', ['category_id' => $cat, 'name' => 'Chai', 'price' => 20])->json('data.id');

        $api->postJson('/api/v1/stock/movements', ['type' => 'purchase', 'ingredient_id' => $milk, 'qty' => 1000])->assertCreated()->assertJsonPath('data.qty_on_hand', 1000);
        $api->postJson('/api/v1/stock/movements', ['type' => 'wastage', 'ingredient_id' => $milk, 'qty' => 100])->assertJsonPath('data.qty_on_hand', 900);
        $api->postJson('/api/v1/stock/movements', ['type' => 'count', 'ingredient_id' => $milk, 'counted_qty' => 850])->assertJsonPath('data.qty_on_hand', 850);
        $api->putJson("/api/v1/menu/items/{$item}/recipe", ['ingredients' => [['ingredient_id' => $milk, 'qty' => 150]]])->assertOk()->assertJsonCount(1, 'data');
        $api->deleteJson("/api/v1/ingredients/{$milk}")->assertStatus(409);

        $outlet = (int) Outlet::value('id');
        $bill = Bill::factory()->create(['tenant_id' => $tenant->id, 'outlet_id' => $outlet, 'user_id' => $owner->id, 'status' => 'paid']);
        DB::table('bill_items')->insert(['tenant_id' => $tenant->id, 'bill_id' => $bill->id, 'client_uuid' => (string) Str::uuid(), 'item_id' => $item,
            'name_snapshot' => 'Chai', 'qty' => 3, 'unit_price' => 20, 'line_total' => 60, 'business_date' => $bill->business_date]);

        DeductStock::dispatch($tenant->id, $outlet, [$bill->id, $bill->id]);
        DeductStock::dispatch($tenant->id, $outlet, [$bill->id]);
        $api->getJson('/api/v1/stock')->assertJsonPath('data.0.qty_on_hand', '400.000')->assertJsonPath('data.0.low', true);
        $this->assertSame(1, Alert::where('type', 'low_stock')->count());

        $bill->update(['status' => 'cancelled']);
        DeductStock::dispatch($tenant->id, $outlet, [$bill->id]);
        DeductStock::dispatch($tenant->id, $outlet, [$bill->id]);
        $api->getJson('/api/v1/stock')->assertJsonPath('data.0.qty_on_hand', '850.000');
        $this->assertContains('stock.recipe_set', $this->events());
    }

    public function test_day_close_flags_shortage_and_only_owner_reopens(): void
    {
        [$tenant, , $token] = $this->makeTenant('free');
        $today = TenantClock::today($tenant->id);
        $api = $this->withToken($token);

        $api->postJson('/api/v1/cash-days/open', ['opening_cash' => 500])->assertCreated();
        $api->postJson('/api/v1/cash-days/open')->assertStatus(409);
        $api->postJson('/api/v1/cash-days/close', ['counted_cash' => 300])->assertOk()->assertJsonPath('data.difference', '-200.00');
        $api->postJson('/api/v1/cash-days/close', ['counted_cash' => 300])->assertStatus(409);
        $this->assertSame(1, Alert::where('type', 'cash_mismatch')->count());

        $cashier = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'cashier']);
        $this->withToken($cashier->createToken('c', ['user'])->plainTextToken)
            ->postJson('/api/v1/cash-days/reopen', ['business_date' => $today, 'reason' => 'miscount'])->assertForbidden();
        $this->withToken($token)->postJson('/api/v1/cash-days/reopen', ['business_date' => $today, 'reason' => 'miscount'])->assertOk()->assertJsonPath('data.closed_at', null);
        $this->assertSame(['day.opened', 'day.closed', 'day.reopened'], array_values(array_intersect($this->events(), ['day.opened', 'day.closed', 'day.reopened'])));
    }

    public function test_tenants_cannot_see_each_others_records(): void
    {
        [, , $a] = $this->makeTenant('pro');
        [, , $b] = $this->makeTenant('pro');

        $customer = $this->withToken($a)->postJson('/api/v1/customers', ['phone' => '9876543210'])->json('data.id');
        $supplier = $this->withToken($a)->postJson('/api/v1/suppliers', ['name' => 'X'])->json('data.id');
        $expense = $this->withToken($a)->postJson('/api/v1/expenses', ['category_id' => $this->category('gas'), 'amount' => 10])->json('data.id');

        $this->withToken($b)->getJson("/api/v1/customers/{$customer}")->assertNotFound();
        $this->withToken($b)->getJson("/api/v1/suppliers/{$supplier}")->assertNotFound();
        $this->withToken($b)->getJson("/api/v1/expenses/{$expense}")->assertNotFound();
        $this->withToken($b)->postJson('/api/v1/customers', ['phone' => '9876543210'])->assertCreated();
        $this->withToken($b)->getJson('/api/v1/customers')->assertJsonCount(1, 'data');
    }
}
