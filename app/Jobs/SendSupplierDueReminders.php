<?php

namespace App\Jobs;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Services\ActivityLogger;
use App\Services\AlertService;
use App\Services\Entitlements;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Daily: unpaid supplier bills due within 2 days (or overdue) raise a supplier_due alert, once per bill per day.
 * WhatsApp delivery of the alert is added in Phase 9.
 */
class SendSupplierDueReminders implements ShouldQueue
{
    use Queueable;

    public const DAYS_AHEAD = 2;

    public function __construct()
    {
        $this->onQueue('reports');
    }

    public function handle(AlertService $alerts, ActivityLogger $activity, Entitlements $entitlements): void
    {
        $bills = DB::table('supplier_bills')->join('suppliers', 'suppliers.id', '=', 'supplier_bills.supplier_id')
            ->join('tenants', 'tenants.id', '=', 'supplier_bills.tenant_id')
            ->whereIn('supplier_bills.status', ['unpaid', 'partial'])->whereNotNull('supplier_bills.due_date')
            ->where('supplier_bills.due_date', '<=', now()->addDays(self::DAYS_AHEAD + 1)->toDateString())
            ->where('tenants.status', 'active')
            ->get(['supplier_bills.*', 'suppliers.name as supplier_name', 'tenants.timezone']);

        foreach ($bills as $bill) {
            if (! $entitlements->allows((int) $bill->tenant_id, 'supplier_dues')) {
                continue;
            }
            $today = now($bill->timezone)->startOfDay();
            $daysLeft = (int) $today->diffInDays(Carbon::parse($bill->due_date, $bill->timezone), false);
            if ($daysLeft > self::DAYS_AHEAD) {
                continue;
            }

            $open = Money::from((string) $bill->amount)->sub(Money::from((string) $bill->paid_amount))->toDecimal();
            $when = $daysLeft < 0 ? 'overdue by '.abs($daysLeft).' day(s)' : ($daysLeft === 0 ? 'due today' : "due in {$daysLeft} day(s)");
            $alert = $alerts->raise((int) $bill->tenant_id, AlertType::SupplierDue, "₹{$open} to {$bill->supplier_name} is {$when}.",
                $daysLeft < 0 ? AlertSeverity::Warning : AlertSeverity::Info,
                ['supplier_bill_id' => $bill->id, 'days_left' => $daysLeft, 'amount' => $open], 'supplier_bill', (int) $bill->id,
                (int) $bill->outlet_id, null, $today->toDateString());

            if ($alert->wasRecentlyCreated) {
                $activity->log('supplier.due_reminder', ['bill' => $bill->bill_ref ?? $bill->id, 'days_left' => $daysLeft], null, [
                    'tenant_id' => (int) $bill->tenant_id, 'outlet_id' => (int) $bill->outlet_id, 'actor' => null,
                ]);
            }
        }
    }
}
