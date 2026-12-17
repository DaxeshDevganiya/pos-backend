<?php

namespace App\Http\Controllers;

use App\Enums\SyncLogDirection;
use App\Models\Addon;
use App\Models\AddonGroup;
use App\Models\Category;
use App\Models\Combo;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\OutletItemPrice;
use App\Models\SyncLog;
use App\Models\TaxRate;
use App\Models\TenantSetting;
use App\Services\Entitlements;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GET /sync/pull?since=ISO8601 — server-owned data changed at or after `since` (inclusive, so rows written in the
 * same second as the last server_time are never missed; the app upserts, so repeats are harmless).
 * Soft-deleted rows come back as tombstones. For every changed item the app should replace its combos and
 * add-on group links with the ones sent here. Store `server_time` as the next `since`.
 */
class SyncPullController extends Controller
{
    /** @var array<string, class-string<Model>> */
    private const TYPES = [
        'tax_rates' => TaxRate::class,
        'categories' => Category::class,
        'items' => Item::class,
        'item_variants' => ItemVariant::class,
        'addon_groups' => AddonGroup::class,
        'addons' => Addon::class,
        'dining_tables' => DiningTable::class,
        'outlet_item_prices' => OutletItemPrice::class,
        'settings' => TenantSetting::class,
        'customers' => Customer::class,
    ];

    public function __invoke(Request $request, Entitlements $entitlements): JsonResponse
    {
        $request->validate(['since' => ['nullable', 'date']]);
        $started = microtime(true);
        $serverTime = now();
        $since = $request->filled('since') ? Carbon::parse($request->input('since'))->utc() : null;
        $outletId = $request->attributes->get('outlet_id');
        $tenantId = (int) TenantContext::current();

        $data = [];
        $total = 0;
        foreach (self::TYPES as $type => $class) {
            $query = in_array(SoftDeletes::class, class_uses_recursive($class), true) ? $class::withTrashed() : $class::query();
            $since && $query->where((new $class)->qualifyColumn('updated_at'), '>=', $since);
            $this->forOutlet($type, $query, $outletId);

            $rows = $query->orderBy('id')->get();
            $live = $rows->filter(fn (Model $m) => $m->getAttribute('deleted_at') === null);
            $dead = $rows->diff($live);

            $data[$type] = [
                'rows' => $live->values()->map->toArray(),
                'deleted' => $dead->map(fn (Model $m) => array_filter(['id' => $m->getKey(), 'client_uuid' => $m->getAttribute('client_uuid')]))->values(),
            ];
            $total += $rows->count();
        }

        $itemIds = collect($data['items']['rows'])->pluck('id')->all();
        $data['item_links'] = [
            'item_ids' => $itemIds,
            'combos' => $itemIds ? Combo::whereIn('item_id', $itemIds)->orderBy('id')->get() : [],
            'addon_groups' => $itemIds ? DB::table('item_addon_groups')->where('tenant_id', $tenantId)->whereIn('item_id', $itemIds)->get(['item_id', 'addon_group_id']) : [],
        ];

        $ent = $entitlements->all($tenantId);
        $data['entitlements'] = ['plan' => $ent['plan'], 'features' => collect($ent['features'])->map(fn ($f) => ['enabled' => $f['enabled'], 'limit' => $f['limit']])];

        if ($deviceId = $request->attributes->get('device_id')) {
            SyncLog::create([
                'device_id' => $deviceId, 'direction' => SyncLogDirection::Pull, 'records_ok' => $total,
                'duration_ms' => (int) ((microtime(true) - $started) * 1000), 'app_version' => $request->header('X-App-Version'),
            ]);
        }

        return response()->json(['server_time' => $serverTime->toIso8601String(), 'full' => $since === null, 'data' => $data]);
    }

    /** @param Builder<covariant Model> $query */
    private function forOutlet(string $type, Builder $query, mixed $outletId): void
    {
        if (! $outletId) {
            return;
        }

        match ($type) {
            'dining_tables', 'outlet_item_prices' => $query->where('outlet_id', $outletId),
            'settings' => $query->whereIn('outlet_id', [0, $outletId]),
            default => null,
        };
    }
}
