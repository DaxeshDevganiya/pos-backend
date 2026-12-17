<?php

namespace App\Jobs;

use App\Services\Entitlements;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Stock (Pro): for each sold line, deduct its recipe from outlet stock and write `sale` stock_movements.
 * A recipe row for the exact variant wins over the item-level row. Idempotent per bill (ref_type = bill).
 */
class DeductStock implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @param array<int, int> $billIds */
    public function __construct(public readonly int $tenantId, public readonly int $outletId, public readonly array $billIds)
    {
        $this->onQueue('sync');
    }

    public function handle(Entitlements $entitlements): void
    {
        if (! $entitlements->allows($this->tenantId, 'stock')) {
            return;
        }

        $recipes = DB::table('recipe_items')->where('tenant_id', $this->tenantId)->get()->groupBy('item_id');
        if ($recipes->isEmpty()) {
            return;
        }

        foreach ($this->billIds as $billId) {
            DB::transaction(function () use ($billId, $recipes) {
                $bill = DB::table('bills')->where('id', $billId)->where('tenant_id', $this->tenantId)->lockForUpdate()->first(['id', 'status', 'business_date']);
                if (! $bill || ! in_array($bill->status, ['paid', 'tab'], true)
                    || DB::table('stock_movements')->where('ref_type', 'bill')->where('ref_id', $billId)->exists()) {
                    return;
                }

                $use = [];
                foreach (DB::table('bill_items')->where('bill_id', $billId)->get(['item_id', 'variant_id', 'qty']) as $line) {
                    $rows = $recipes->get($line->item_id, collect());
                    $exact = $rows->where('variant_id', $line->variant_id)->whereNotNull('variant_id');
                    foreach (($exact->isNotEmpty() ? $exact : $rows->whereNull('variant_id')) as $r) {
                        $use[$r->ingredient_id] = ($use[$r->ingredient_id] ?? 0) + (float) $r->qty * (float) $line->qty;
                    }
                }
                if ($use === []) {
                    return;
                }

                $now = now();
                DB::table('stock_movements')->insert(array_map(fn ($ing, $qty) => [
                    'tenant_id' => $this->tenantId, 'outlet_id' => $this->outletId, 'ingredient_id' => $ing, 'type' => 'sale',
                    'qty' => round(-$qty, 3), 'ref_type' => 'bill', 'ref_id' => $billId, 'business_date' => $bill->business_date, 'created_at' => $now,
                ], array_keys($use), $use));

                foreach ($use as $ing => $qty) {
                    DB::table('outlet_stock')->upsert(
                        [['tenant_id' => $this->tenantId, 'outlet_id' => $this->outletId, 'ingredient_id' => $ing, 'qty_on_hand' => round(-$qty, 3), 'updated_at' => $now]],
                        ['tenant_id', 'outlet_id', 'ingredient_id'],
                        ['qty_on_hand' => DB::raw('qty_on_hand - '.round($qty, 3)), 'updated_at' => $now],
                    );
                }
            });
        }
    }
}
