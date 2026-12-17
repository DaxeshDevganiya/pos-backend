<?php

namespace Tests\Feature;

use App\Contracts\MenuAiParser;
use App\Events\MenuPriceChanged;
use App\Jobs\ScanMenuWithAI;
use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\MenuScan;
use App\Models\Outlet;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\MenuAi\FakeMenuAiParser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\RefreshDatabaseFast;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class MenuTest extends TestCase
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
        return ActivityLog::pluck('event')->all();
    }

    /** @return array{0: string, 1: int} token, item id */
    private function menu(string $token): array
    {
        $cat = $this->withToken($token)->postJson('/api/v1/menu/categories', ['name' => 'Tea'])->assertCreated()->json('data.id');
        $item = $this->withToken($token)->postJson('/api/v1/menu/items', ['category_id' => $cat, 'name' => 'Chai', 'price' => 20])
            ->assertCreated()->json('data.id');

        return [$token, $item];
    }

    private function images(int $n = 2): array
    {
        return array_map(fn ($i) => UploadedFile::fake()->image("menu{$i}.jpg"), range(1, $n));
    }

    public function test_crud_covers_every_menu_table(): void
    {
        [, , $token] = $this->makeTenant('pro');
        [, $item] = $this->menu($token);
        $api = fn () => $this->withToken($token);

        $tax = $api()->postJson('/api/v1/menu/tax-rates', ['name' => 'GST 5%', 'rate' => 5, 'is_default' => true])->assertCreated()->json('data.id');
        $var = $api()->postJson('/api/v1/menu/variants', ['item_id' => $item, 'label' => 'Large', 'price' => 30])->assertCreated()->json('data.id');
        $grp = $api()->postJson('/api/v1/menu/addon-groups', ['name' => 'Extras', 'max_select' => 2])->assertCreated()->json('data.id');
        $api()->postJson('/api/v1/menu/addons', ['addon_group_id' => $grp, 'name' => 'Ginger', 'price' => 5])->assertCreated();
        $combo = $api()->postJson('/api/v1/menu/items', ['category_id' => Item::find($item)->category_id, 'name' => 'Chai + Samosa', 'price' => 30])->json('data.id');
        $api()->postJson('/api/v1/menu/combos', ['item_id' => $combo, 'component_item_id' => $item, 'component_variant_id' => $var])->assertCreated();
        $table = $api()->postJson('/api/v1/menu/tables', ['outlet_id' => Outlet::first()->id, 'label' => 'T1', 'seats' => 4])->assertCreated();
        $this->assertNotNull($table->json('data.qr_token'), 'Pro gets QR ordering');

        $api()->patchJson("/api/v1/menu/items/{$item}", ['tax_rate_id' => $tax, 'addon_group_ids' => [$grp]])
            ->assertOk()->assertJsonPath('data.addon_group_ids', [$grp])->assertJsonPath('data.variants.0.label', 'Large');
        $api()->getJson('/api/v1/menu/items')->assertOk()->assertJsonCount(2, 'data');
        $api()->getJson("/api/v1/menu/variants?item_id={$item}")->assertJsonCount(1, 'data');

        $api()->deleteJson('/api/v1/menu/categories/'.Item::find($item)->category_id)->assertStatus(409)->assertJsonPath('error.code', 'category_not_empty');
        $api()->deleteJson("/api/v1/menu/addon-groups/{$grp}")->assertOk();
        $this->assertSame(0, DB::table('item_addon_groups')->count());
        $api()->deleteJson("/api/v1/menu/variants/{$var}")->assertOk();
        $this->assertSoftDeleted('item_variants', ['id' => $var]);

        foreach (['menu.category_created', 'menu.item_created', 'menu.item_updated', 'menu.addon_group_deleted'] as $e) {
            $this->assertContains($e, $this->events());
        }
    }

    public function test_validation_and_tenant_isolation(): void
    {
        [, , $a] = $this->makeTenant('free');
        [, , $b] = $this->makeTenant('free');
        [, $item] = $this->menu($a);
        $catA = Item::find($item)->category_id;

        $this->withToken($b)->getJson("/api/v1/menu/items/{$item}")->assertNotFound();
        $this->withToken($b)->patchJson("/api/v1/menu/items/{$item}", ['price' => 1])->assertNotFound();
        $this->withToken($b)->deleteJson("/api/v1/menu/items/{$item}")->assertNotFound();
        $this->withToken($b)->getJson('/api/v1/menu/items')->assertJsonCount(0, 'data');
        // Can't hang an item off another cafe's category.
        $this->withToken($b)->postJson('/api/v1/menu/items', ['category_id' => $catA, 'name' => 'X', 'price' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('category_id', 'error.details');
        $this->withToken($a)->postJson('/api/v1/menu/items', ['category_id' => $catA, 'name' => 'X', 'price' => 1.234])->assertStatus(422);
        $table = $this->withToken($a)->postJson('/api/v1/menu/tables', ['outlet_id' => Outlet::where('tenant_id', Item::find($item)->tenant_id)->value('id'), 'label' => 'T1']);
        $this->assertNull($table->json('data.qr_token'), 'Free: no QR ordering');
    }

    public function test_roles_can_read_but_only_owner_and_manager_write(): void
    {
        [$t, , $owner] = $this->makeTenant('pro');
        [, $item] = $this->menu($owner);
        $cashier = User::factory()->create(['tenant_id' => $t->id, 'role' => 'cashier'])->createToken('c', ['user'])->plainTextToken;
        $manager = User::factory()->create(['tenant_id' => $t->id, 'role' => 'manager'])->createToken('m', ['user'])->plainTextToken;

        $this->withToken($cashier)->getJson('/api/v1/menu/items')->assertOk();
        $this->withToken($cashier)->patchJson("/api/v1/menu/items/{$item}", ['price' => 99])->assertStatus(403);
        $this->withToken($cashier)->patchJson("/api/v1/menu/items/{$item}/availability", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->withToken($manager)->patchJson("/api/v1/menu/items/{$item}", ['price' => 21])->assertOk();
        $this->assertContains('menu.item_availability', $this->events());
    }

    public function test_price_change_over_20_percent_raises_alert(): void
    {
        Event::fake([MenuPriceChanged::class]);
        [, , $token] = $this->makeTenant('free');
        [, $item] = $this->menu($token);

        $this->withToken($token)->patchJson("/api/v1/menu/items/{$item}", ['price' => 24])->assertOk();   // +20%: logged, no alert
        Event::assertNotDispatched(MenuPriceChanged::class);
        $this->withToken($token)->patchJson("/api/v1/menu/items/{$item}", ['name' => 'Kadak Chai'])->assertOk();   // no price change
        $this->withToken($token)->patchJson("/api/v1/menu/items/{$item}", ['price' => 30])->assertOk();   // +25%
        Event::assertDispatched(MenuPriceChanged::class, fn ($e) => $e->old === '24.00' && $e->new === '30.00' && $e->changePct === 25.0);

        $logs = ActivityLog::where('event', 'menu.price_changed')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertFalse($logs[0]->data['alert']);
        $this->assertTrue($logs[1]->data['alert']);
    }

    public function test_pull_returns_only_changed_rows_tombstones_and_entitlements(): void
    {
        [$t, , $token] = $this->makeTenant('pro');
        [, $item] = $this->menu($token);
        $other = $this->withToken($token)->postJson('/api/v1/menu/items', ['category_id' => Item::find($item)->category_id, 'name' => 'Coffee', 'price' => 40])->json('data.id');
        [, , $otherTenant] = $this->makeTenant('pro');
        $this->menu($otherTenant);

        $full = $this->withToken($token)->getJson('/api/v1/sync/pull')->assertOk();
        $this->assertTrue($full->json('full'));
        $this->assertCount(2, $full->json('data.items.rows'), 'no rows from the other cafe');
        $full->assertJsonPath('data.entitlements.features.loyalty.enabled', true);

        $this->travel(5)->seconds();
        $since = now()->toIso8601String();
        $this->travel(5)->seconds();
        $this->withToken($token)->patchJson("/api/v1/menu/items/{$item}", ['price' => 22])->assertOk();
        $this->withToken($token)->deleteJson("/api/v1/menu/items/{$other}")->assertOk();

        $delta = $this->withToken($token)->getJson('/api/v1/sync/pull?since='.urlencode($since))->assertOk();
        $this->assertSame([$item], array_column($delta->json('data.items.rows'), 'id'));
        $this->assertSame($other, $delta->json('data.items.deleted.0.id'));
        $this->assertNotEmpty($delta->json('data.items.deleted.0.client_uuid'));
        $this->assertSame([], $delta->json('data.categories.rows'), 'unchanged category not resent');
        $this->assertSame([$item], $delta->json('data.item_links.item_ids'));

        $later = $this->withToken($token)->getJson('/api/v1/sync/pull?since='.urlencode($delta->json('server_time')))->assertOk();
        $this->travel(5)->seconds();
        $this->assertSame([], $this->withToken($token)->getJson('/api/v1/sync/pull?since='.urlencode(now()->toIso8601String()))->json('data.items.rows'));
        $this->assertNotNull($later->json('server_time'));
    }

    public function test_pull_from_a_device_is_logged_and_outlet_scoped(): void
    {
        [$t, , $owner] = $this->makeTenant('pro');
        $dev = $this->withToken($owner)->postJson('/api/v1/devices/register', ['device_uuid' => (string) Str::uuid()])->json();
        $outlet2 = Outlet::factory()->create(['tenant_id' => $t->id]);
        $this->withToken($owner)->postJson('/api/v1/menu/tables', ['outlet_id' => $dev['device']['outlet_id'], 'label' => 'T1'])->assertCreated();
        $this->withToken($owner)->postJson('/api/v1/menu/tables', ['outlet_id' => $outlet2->id, 'label' => 'T1'])->assertCreated();

        $res = $this->withToken($dev['token'])->getJson('/api/v1/sync/pull')->assertOk();
        $this->assertCount(1, $res->json('data.dining_tables.rows'));
        $this->assertSame(1, SyncLog::where('direction', 'pull')->count());
    }

    public function test_high_confidence_ocr_goes_straight_to_review_and_confirm_creates_the_menu(): void
    {
        [, , $token] = $this->makeTenant('free');
        $this->withToken($token)->postJson('/api/v1/menu/categories', ['name' => 'beverages'])->assertCreated();
        $draft = ['categories' => [
            ['name' => 'Beverages', 'items' => [['name' => 'Chai', 'price' => '20'], ['name' => 'Lassi', 'variants' => [['label' => 'Small', 'price' => '40'], ['label' => 'Big', 'price' => '60']]]]],
            ['name' => 'Snacks', 'items' => [['name' => 'Samosa', 'price' => '15', 'is_veg' => true]]],
        ]];

        $scan = $this->withToken($token)->post('/api/v1/menu/scans', ['images' => $this->images(), 'ocr_confidence' => 82, 'draft' => $draft], ['Accept' => 'application/json'])
            ->assertStatus(202)->assertJsonPath('data.status', 'review')->assertJsonPath('data.source', 'ocr')->json('data.id');

        $this->withToken($token)->postJson("/api/v1/menu/scans/{$scan}/confirm")->assertOk()
            ->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.items_created', 3);

        $this->assertSame(2, Category::count(), 'existing "beverages" reused, Snacks created');
        $lassi = Item::where('name', 'Lassi')->firstOrFail();
        $this->assertSame(['40.00', true], [$lassi->price, $lassi->has_variants]);
        $this->assertSame(2, ItemVariant::where('item_id', $lassi->id)->count());
        $this->withToken($token)->postJson("/api/v1/menu/scans/{$scan}/confirm")->assertStatus(409)->assertJsonPath('error.code', 'scan_not_ready');
        foreach (['menu.scan_started', 'menu.scan_ocr_done', 'menu.scan_confirmed'] as $e) {
            $this->assertContains($e, $this->events());
        }
    }

    public function test_low_confidence_falls_back_to_ai_and_review_edits_win(): void
    {
        [, , $token] = $this->makeTenant('free');

        $scan = $this->withToken($token)->post('/api/v1/menu/scans', ['images' => $this->images(1), 'ocr_confidence' => 40, 'draft' => ['categories' => []]], ['Accept' => 'application/json'])
            ->assertStatus(202)->assertJsonPath('data.source', 'ai')->json('data.id');

        // queue is sync in tests, so the AI job already ran
        $this->withToken($token)->getJson("/api/v1/menu/scans/{$scan}")->assertJsonPath('data.status', 'review')
            ->assertJsonPath('data.draft.categories.0.name', 'Beverages');
        $this->assertContains('menu.scan_ai_fallback', $this->events());

        $this->withToken($token)->postJson("/api/v1/menu/scans/{$scan}/confirm", ['categories' => [
            ['name' => 'Tea', 'items' => [['name' => 'Ginger Chai', 'price' => 25]]],
        ]])->assertOk()->assertJsonPath('data.items_created', 1);
        $this->assertSame(['Ginger Chai'], Item::pluck('name')->all());
    }

    public function test_ai_failure_marks_scan_failed(): void
    {
        $parser = new FakeMenuAiParser;
        $parser->fail = 'Gemini quota exceeded';
        $this->app->instance(MenuAiParser::class, $parser);
        [, , $token] = $this->makeTenant('free');

        try {
            $this->withToken($token)->post('/api/v1/menu/scans', ['images' => $this->images(1)], ['Accept' => 'application/json']);
        } catch (RuntimeException) {
            // the sync queue rethrows after calling failed()
        }
        $scan = MenuScan::firstOrFail();
        (new ScanMenuWithAI($scan->tenant_id, $scan->id))->failed(new RuntimeException('Gemini quota exceeded'));

        $this->assertSame('failed', $scan->fresh()->status->value);
        $this->assertSame('Gemini quota exceeded', $scan->fresh()->error);
        $this->assertContains('menu.scan_failed', $this->events());
    }

    public function test_confirm_is_atomic(): void
    {
        [, , $token] = $this->makeTenant('free');
        $scan = $this->withToken($token)->post('/api/v1/menu/scans', ['images' => $this->images(1)], ['Accept' => 'application/json'])->json('data.id');

        Item::creating(function (Item $i) {
            if ($i->name === 'Samosa') {
                throw new RuntimeException('db down');
            }
        });

        try {
            $this->withToken($token)->postJson("/api/v1/menu/scans/{$scan}/confirm")->assertStatus(500);
        } catch (RuntimeException) {
        }

        $this->assertSame(0, Item::count());
        $this->assertSame(0, Category::count());
        $this->assertSame(0, ItemVariant::count());
        $this->assertSame('review', MenuScan::find($scan)->status->value);
    }

    public function test_scan_limit_is_enforced(): void
    {
        [, , $free] = $this->makeTenant('free');

        for ($i = 0; $i < 3; $i++) {
            $this->withToken($free)->post('/api/v1/menu/scans', ['images' => $this->images(1)], ['Accept' => 'application/json'])->assertStatus(202);
        }
        $this->withToken($free)->post('/api/v1/menu/scans', ['images' => $this->images(1)], ['Accept' => 'application/json'])
            ->assertStatus(402)->assertJsonPath('error.code', 'limit_reached');
        $this->assertSame(3, MenuScan::count());

        $this->withToken($free)->post('/api/v1/menu/scans', ['images' => $this->images(6)], ['Accept' => 'application/json'])->assertStatus(422);
    }
}
