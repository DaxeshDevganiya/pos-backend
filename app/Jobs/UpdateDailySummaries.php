<?php

namespace App\Jobs;

use App\Models\CashDay;
use App\Models\DailySummary;
use App\Models\Tenant;
use App\Support\Money;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Rebuilds daily_summaries (and the computed side of cash_days) for the given dates from raw bills.
 * Always a full recompute of the day, so running it twice, or out of order, gives the same result.
 * Sales count bills in status paid or tab; cancelled bills are counted separately; refunded bills are excluded.
 */
class UpdateDailySummaries implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @param array<int, string> $dates Y-m-d business dates */
    public function __construct(public readonly int $tenantId, public readonly int $outletId, public readonly array $dates)
    {
        $this->onQueue('sync');
    }

    public function handle(): void
    {
        TenantContext::run($this->tenantId, function () {
            $tz = (string) (Tenant::whereKey($this->tenantId)->value('timezone') ?? 'UTC');
            foreach (array_unique($this->dates) as $date) {
                DB::transaction(fn () => $this->rebuild($date, $tz));
            }
        });
    }

    private function rebuild(string $date, string $tz): void
    {
        $scope = fn ($q, string $table = 'bills') => $q->where("{$table}.tenant_id", $this->tenantId)
            ->where("{$table}.outlet_id", $this->outletId)->where("{$table}.business_date", $date);

        $byStatus = $scope(DB::table('bills'))->groupBy('status')
            ->selectRaw('status, count(*) c, sum(subtotal) subtotal, sum(discount) discount, sum(tax_total) tax, sum(total) total')
            ->get()->keyBy('status');
        $sum = fn (string $field) => Money::from((string) ($byStatus['paid']->{$field} ?? 0))->add(Money::from((string) ($byStatus['tab']->{$field} ?? 0)));
        $count = (int) ($byStatus['paid']->c ?? 0) + (int) ($byStatus['tab']->c ?? 0);

        $modes = $scope(DB::table('bill_payments')->join('bills', 'bills.id', '=', 'bill_payments.bill_id'))
            ->whereIn('bills.status', ['paid', 'tab'])->groupBy('bill_payments.mode')
            ->selectRaw('bill_payments.mode, sum(bill_payments.amount) amount')->pluck('amount', 'mode');
        $mode = fn (string $m) => Money::from((string) ($modes[$m] ?? 0));

        $expenses = DB::table('expenses')->where('tenant_id', $this->tenantId)->where('outlet_id', $this->outletId)
            ->where('business_date', $date)->whereNull('deleted_at')
            ->selectRaw("coalesce(sum(amount), 0) total, coalesce(sum(case when mode = 'cash' then amount else 0 end), 0) cash")->first();

        $hourly = [];
        foreach ($scope(DB::table('bills'))->whereIn('status', ['paid', 'tab'])->get(['billed_at', 'total']) as $b) {
            $h = Carbon::parse($b->billed_at, 'UTC')->setTimezone($tz)->format('H');
            $hourly[$h] = Money::from((string) ($hourly[$h] ?? '0'))->add(Money::from((string) $b->total))->toDecimal();
        }
        ksort($hourly);

        $top = $scope(DB::table('bill_items')->join('bills', 'bills.id', '=', 'bill_items.bill_id'))
            ->whereIn('bills.status', ['paid', 'tab'])->groupBy('bill_items.item_id')
            ->selectRaw('bill_items.item_id, sum(bill_items.qty) qty, sum(bill_items.line_total) rev')
            ->orderByDesc('qty')->orderBy('bill_items.item_id')->limit(5)->get()
            ->map(fn ($r) => ['item_id' => (int) $r->item_id, 'qty' => (float) $r->qty, 'rev' => Money::from((string) $r->rev)->toDecimal()])->all();

        $net = $sum('subtotal')->sub($sum('discount'));
        $exp = Money::from((string) $expenses->total);
        $totals = $sum('total');

        DailySummary::updateOrCreate(
            ['tenant_id' => $this->tenantId, 'outlet_id' => $this->outletId, 'business_date' => $date],
            [
                'bills_count' => $count, 'gross_sales' => $sum('subtotal')->toDecimal(), 'discounts' => $sum('discount')->toDecimal(),
                'tax_total' => $sum('tax')->toDecimal(), 'net_sales' => $net->toDecimal(),
                'cash_sales' => $mode('cash')->toDecimal(), 'upi_sales' => $mode('upi')->toDecimal(),
                'card_sales' => $mode('card')->toDecimal(), 'tab_sales' => $mode('tab')->toDecimal(),
                'expenses' => $exp->toDecimal(), 'est_profit' => $net->sub($exp)->toDecimal(),
                'cancelled_count' => (int) ($byStatus['cancelled']->c ?? 0),
                'cancelled_value' => Money::from((string) ($byStatus['cancelled']->total ?? 0))->toDecimal(),
                'avg_bill_value' => $count ? Money::fromPaise(intdiv($totals->paise(), $count))->toDecimal() : '0.00',
                'hourly_sales' => $hourly ?: null, 'top_items' => $top ?: null, 'recalculated_at' => now(),
            ],
        );

        $day = CashDay::where('outlet_id', $this->outletId)->where('business_date', $date)->lockForUpdate()->first();
        if ($day) {
            $expected = Money::from((string) $day->opening_cash)->add($mode('cash'))->sub(Money::from((string) $expenses->cash));
            $day->fill([
                'cash_sales' => $mode('cash')->toDecimal(), 'cash_expenses' => Money::from((string) $expenses->cash)->toDecimal(),
                'expected_cash' => $expected->toDecimal(),
                'difference' => $day->counted_cash === null ? null : Money::from((string) $day->counted_cash)->sub($expected)->toDecimal(),
            ]);
            $day->isDirty() && $day->save();
        }
    }
}
