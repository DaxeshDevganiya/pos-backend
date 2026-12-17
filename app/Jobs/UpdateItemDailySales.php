<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** Rebuilds item_daily_sales for the given dates (paid and tab bills). variant_id 0 = no variant. */
class UpdateItemDailySales implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @param array<int, string> $dates */
    public function __construct(public readonly int $tenantId, public readonly int $outletId, public readonly array $dates)
    {
        $this->onQueue('sync');
    }

    public function handle(): void
    {
        foreach (array_unique($this->dates) as $date) {
            DB::transaction(function () use ($date) {
                DB::table('item_daily_sales')->where('tenant_id', $this->tenantId)->where('outlet_id', $this->outletId)
                    ->where('business_date', $date)->delete();

                $now = now();
                $rows = DB::table('bill_items')->join('bills', 'bills.id', '=', 'bill_items.bill_id')
                    ->where('bills.tenant_id', $this->tenantId)->where('bills.outlet_id', $this->outletId)
                    ->where('bills.business_date', $date)->whereIn('bills.status', ['paid', 'tab'])
                    ->groupBy('bill_items.item_id', DB::raw('coalesce(bill_items.variant_id, 0)'))
                    ->selectRaw('bill_items.item_id, coalesce(bill_items.variant_id, 0) variant_id, sum(bill_items.qty) qty, sum(bill_items.line_total) revenue')
                    ->get()
                    ->map(fn ($r) => [
                        'tenant_id' => $this->tenantId, 'outlet_id' => $this->outletId, 'business_date' => $date,
                        'item_id' => $r->item_id, 'variant_id' => $r->variant_id, 'qty' => $r->qty, 'revenue' => $r->revenue,
                        'created_at' => $now, 'updated_at' => $now,
                    ])->all();

                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('item_daily_sales')->insert($chunk);
                }
            });
        }
    }
}
