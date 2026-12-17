<?php

namespace App\Jobs;

use App\Services\Entitlements;
use App\Services\StockService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Stock (Pro). A paid/tab bill deducts its recipes once (`sale` movements, ref bill); a bill that was later
 * cancelled or refunded gets the same quantities back once (`adjustment` movements, ref bill_reversal).
 * A recipe row for the exact variant wins over the item-level row. Safe to run any number of times.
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

    public function handle(Entitlements $entitlements, StockService $stock): void
    {
        if (! $entitlements->allows($this->tenantId, 'stock')) {
            return;
        }

        $recipes = DB::table('recipe_items')->where('tenant_id', $this->tenantId)->get()->groupBy('item_id');
        if ($recipes->isEmpty()) {
            return;
        }

        foreach (array_unique($this->billIds) as $billId) {
            DB::transaction(function () use ($billId, $recipes, $stock) {
                $bill = DB::table('bills')->where('id', $billId)->where('tenant_id', $this->tenantId)->lockForUpdate()->first(['id', 'status', 'business_date']);
                if (! $bill) {
                    return;
                }

                $deducted = DB::table('stock_movements')->where('ref_type', 'bill')->where('ref_id', $billId)->exists();
                $reversed = DB::table('stock_movements')->where('ref_type', 'bill_reversal')->where('ref_id', $billId)->exists();
                $sold = in_array($bill->status, ['paid', 'tab'], true);

                if ($sold && ! $deducted) {
                    foreach ($this->usage($billId, $recipes) as $ing => $qty) {
                        $stock->move($this->tenantId, $this->outletId, $ing, 'sale', -$qty, 'bill', $billId, $bill->business_date);
                    }
                } elseif (! $sold && $deducted && ! $reversed) {
                    $moves = DB::table('stock_movements')->where('ref_type', 'bill')->where('ref_id', $billId)->get(['ingredient_id', 'qty']);
                    foreach ($moves as $m) {
                        $stock->move($this->tenantId, $this->outletId, (int) $m->ingredient_id, 'adjustment', -(float) $m->qty, 'bill_reversal', $billId, $bill->business_date);
                    }
                }
            });
        }
    }

    /**
     * @param  Collection<int|string, Collection<int, \stdClass>>  $recipes
     * @return array<int, float> ingredient_id => qty used
     */
    private function usage(int $billId, $recipes): array
    {
        $use = [];
        foreach (DB::table('bill_items')->where('bill_id', $billId)->get(['item_id', 'variant_id', 'qty']) as $line) {
            $rows = $recipes->get($line->item_id, collect());
            $exact = $rows->whereNotNull('variant_id')->where('variant_id', $line->variant_id);
            foreach (($exact->isNotEmpty() ? $exact : $rows->whereNull('variant_id')) as $r) {
                $use[(int) $r->ingredient_id] = ($use[(int) $r->ingredient_id] ?? 0) + (float) $r->qty * (float) $line->qty;
            }
        }

        return $use;
    }
}
