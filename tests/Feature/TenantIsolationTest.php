<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Tests\RefreshDatabaseFast;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use RefreshDatabaseFast;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();

        foreach ([$this->a, $this->b] as $t) {
            Item::factory()->count(2)->create(['tenant_id' => $t->id]);
            Customer::factory()->count(2)->create(['tenant_id' => $t->id]);
            Bill::factory()->count(2)->create(['tenant_id' => $t->id]);
        }
    }

    public function test_tenant_a_cannot_read_tenant_b_items_bills_or_customers(): void
    {
        $bItem = Item::withoutGlobalScopes()->where('tenant_id', $this->b->id)->firstOrFail();
        $bBill = Bill::withoutGlobalScopes()->where('tenant_id', $this->b->id)->firstOrFail();
        $bCustomer = Customer::withoutGlobalScopes()->where('tenant_id', $this->b->id)->firstOrFail();

        $this->actingAs(User::factory()->create(['tenant_id' => $this->a->id]));

        foreach ([Item::class, Bill::class, Customer::class] as $model) {
            $this->assertSame(2, $model::count());
            $this->assertSame([$this->a->id], $model::pluck('tenant_id')->unique()->values()->all());
        }

        $this->assertNull(Item::find($bItem->id));
        $this->assertNull(Bill::find($bBill->id));
        $this->assertNull(Customer::find($bCustomer->id));
        $this->assertNull(Customer::where('phone', $bCustomer->phone)->first());
        $this->assertSame(0, Item::whereKey($bItem->id)->count());
    }

    public function test_context_switches_between_tenants(): void
    {
        $this->assertSame(2, TenantContext::run($this->a->id, fn () => Bill::count()));
        $this->assertSame(2, TenantContext::run($this->b->id, fn () => Bill::count()));
        $this->assertSame(4, Bill::count(), 'no context means unscoped (CLI/admin)');
    }

    public function test_creating_stamps_tenant_id(): void
    {
        $item = TenantContext::run($this->b->id, fn () => Item::factory()->make(['tenant_id' => null, 'category_id' => 1])->toArray());
        $customer = TenantContext::run($this->b->id, fn () => Customer::create(['client_uuid' => (string) Str::uuid7(), 'phone' => '9111111111']));

        $this->assertSame($this->b->id, $customer->tenant_id);
        $this->assertNull($item['tenant_id']);
    }

    public function test_every_tenant_model_is_scoped(): void
    {
        TenantContext::set($this->a->id);
        $count = 0;

        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            $model = new $class;

            if (! in_array(BelongsToTenant::class, class_uses_recursive($model), true)) {
                continue;
            }

            $count++;
            $this->assertTrue($model instanceof Model);
            $this->assertArrayHasKey(TenantScope::class, $class::query()->removedScopes() + $model->getGlobalScopes(), $class);
            $this->assertStringContainsString('`tenant_id` = ', $class::query()->toRawSql(), $class);
        }

        $this->assertGreaterThan(40, $count);
    }

    public function test_user_model_is_scoped_without_recursing_on_auth(): void
    {
        $user = User::factory()->create(['tenant_id' => $this->a->id]);
        User::factory()->create(['tenant_id' => $this->b->id]);

        $this->actingAs($user);

        $this->assertSame([$this->a->id], User::pluck('tenant_id')->unique()->values()->all());
    }
}
