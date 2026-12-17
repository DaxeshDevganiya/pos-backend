<?php

namespace App\Services;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Models\AlertRule;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Leakage rules (functional spec section 14). Thresholds come from `alert_rules` per tenant, falling back to
 * DEFAULTS; a rule with is_active = false is skipped. Bill-event rules need the `theft_alerts` feature.
 */
class AlertEngine
{
    /** @var array<string, array<string, int|float>> */
    public const DEFAULTS = [
        'deleted_after_print' => [],
        'excess_cancellations' => ['max_per_day' => 3],
        'excess_discount' => ['max_pct' => 20, 'max_amount' => 200],
        'price_override' => [],
        'payment_changed' => [],
        'cash_mismatch' => ['short_amount' => 100],
        'low_stock' => [],
        'supplier_due' => ['days_ahead' => 2],
        'tab_overdue' => ['days' => 30],
        'unsynced_device' => ['hours' => 24],
    ];

    /** @var array<int, array<string, array<string, mixed>|null>> */
    private array $cache = [];

    public function __construct(private readonly AlertService $alerts, private readonly Entitlements $entitlements) {}

    /**
     * The rule's config merged over defaults, or null when the tenant switched the rule off.
     *
     * @return array<string, mixed>|null
     */
    public function config(int $tenantId, string $type): ?array
    {
        if (! isset($this->cache[$tenantId])) {
            $this->cache[$tenantId] = AlertRule::withoutGlobalScopes()->where('tenant_id', $tenantId)->get()
                ->mapWithKeys(fn (AlertRule $r) => [$r->type => $r->is_active ? (array) $r->config : null])->all();
        }
        if (array_key_exists($type, $this->cache[$tenantId]) && $this->cache[$tenantId][$type] === null) {
            return null;
        }

        return ($this->cache[$tenantId][$type] ?? []) + (self::DEFAULTS[$type] ?? []);
    }

    public function forget(int $tenantId): void
    {
        unset($this->cache[$tenantId]);
    }

    /** @param array<int, int> $eventIds */
    public function evaluateEvents(int $tenantId, array $eventIds): void
    {
        if (! $eventIds || ! $this->entitlements->allows($tenantId, 'theft_alerts')) {
            return;
        }

        $events = DB::table('bill_events')->leftJoin('bills', 'bills.id', '=', 'bill_events.bill_id')
            ->leftJoin('users', 'users.id', '=', 'bill_events.user_id')
            ->where('bill_events.tenant_id', $tenantId)->whereIn('bill_events.id', $eventIds)
            ->get(['bill_events.*', 'bills.bill_no', 'bills.subtotal', 'users.name as staff']);

        foreach ($events as $e) {
            $staff = $e->staff ?? 'Staff';
            $bill = $e->bill_no ?? 'a bill';
            $raise = fn (AlertType $type, string $msg, AlertSeverity $sev, array $data = []) => $this->alerts->raise(
                $tenantId, $type, $msg, $sev, $data + ['bill_no' => $e->bill_no, 'reason' => $e->reason],
                'bill_event', (int) $e->id, (int) $e->outlet_id, (int) $e->user_id, $e->business_date,
            );

            match ($e->action) {
                'deleted_after_print' => $this->config($tenantId, 'deleted_after_print') !== null
                    && $raise(AlertType::DeletedAfterPrint, "{$staff} deleted {$bill} after printing (₹{$e->amount}).", AlertSeverity::Critical, ['amount' => $e->amount]),
                'cancelled' => $this->checkCancellations($tenantId, $e, $staff),
                'discount' => $this->checkDiscount($tenantId, $e, $staff, $bill, $raise),
                'price_override' => $this->config($tenantId, 'price_override') !== null
                    && $raise(AlertType::PriceOverride, "{$staff} overrode a price on {$bill}.", AlertSeverity::Warning, ['meta' => json_decode((string) $e->meta, true)]),
                'payment_changed' => $this->config($tenantId, 'payment_changed') !== null
                    && $raise(AlertType::PaymentChanged, "{$staff} changed the payment mode on {$bill}.", AlertSeverity::Warning, ['meta' => json_decode((string) $e->meta, true)]),
                default => null,
            };
        }
    }

    private function checkCancellations(int $tenantId, object $e, string $staff): void
    {
        $rule = $this->config($tenantId, 'excess_cancellations');
        if ($rule === null) {
            return;
        }
        $count = DB::table('bill_events')->where('tenant_id', $tenantId)->where('user_id', $e->user_id)
            ->where('business_date', $e->business_date)->whereIn('action', ['cancelled', 'deleted_after_print'])->count();
        if ($count > (int) $rule['max_per_day']) {
            // one alert per staff member per day: ref is the user
            $this->alerts->raise($tenantId, AlertType::ExcessCancellations, "{$staff} cancelled {$count} bills today (limit {$rule['max_per_day']}).",
                AlertSeverity::Warning, ['count' => $count], 'user', (int) $e->user_id, (int) $e->outlet_id, (int) $e->user_id, $e->business_date);
        }
    }

    private function checkDiscount(int $tenantId, object $e, string $staff, string $bill, \Closure $raise): void
    {
        $rule = $this->config($tenantId, 'excess_discount');
        if ($rule === null || $e->amount === null) {
            return;
        }
        $amount = Money::from((string) $e->amount);
        $subtotal = $e->subtotal !== null ? Money::from((string) $e->subtotal) : null;
        $pct = $subtotal && ! $subtotal->isZero() ? round($amount->paise() * 100 / $subtotal->paise(), 1) : null;

        if ($amount->paise() > (int) round((float) $rule['max_amount'] * 100) || ($pct !== null && $pct > (float) $rule['max_pct'])) {
            $raise(AlertType::ExcessDiscount, "{$staff} gave ₹{$amount->toDecimal()} discount".($pct !== null ? " ({$pct}%)" : '')." on {$bill}.",
                AlertSeverity::Warning, ['amount' => $amount->toDecimal(), 'pct' => $pct]);
        }
    }
}
