<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Loyalty (Pro). Rules:
 *  - points_per_rupee {"rupees_per_point": 10}: floor(bill total / 10) points per paid bill
 *  - nth_visit_free   {"n": 5, "item_id": 12}: every n-th visit earns a free item (logged; redeemed on the phone)
 *  - win_back         {"days": 21, "discount_pct": 10}: offer to lapsed customers (sent by the scheduler, Phase 9)
 * Earning is once per bill (loyalty_ledger.bill_id); customers.loyalty_points caches the ledger sum.
 */
class LoyaltyService
{
    public function __construct(private readonly Entitlements $entitlements, private readonly ActivityLogger $activity) {}

    /**
     * @param  array<int, object{id: int, customer_id: int|null, total: string, status: string, user_id?: int}>  $bills
     */
    public function earnForBills(int $tenantId, iterable $bills): void
    {
        if (! $this->entitlements->allows($tenantId, 'loyalty')) {
            return;
        }

        $rules = DB::table('loyalty_rules')->where('tenant_id', $tenantId)->where('is_active', true)->get();
        if ($rules->isEmpty()) {
            return;
        }

        $now = now();
        $touched = [];
        foreach ($bills as $bill) {
            if (! $bill->customer_id || ! in_array($bill->status, ['paid', 'tab'], true)
                || DB::table('loyalty_ledger')->where('tenant_id', $tenantId)->where('bill_id', $bill->id)->where('points', '>=', 0)->exists()) {
                continue;
            }
            $visits = (int) DB::table('customers')->where('id', $bill->customer_id)->value('visit_count');

            foreach ($rules as $rule) {
                $config = (array) json_decode((string) $rule->config, true);
                [$points, $reason] = match ($rule->type) {
                    'points_per_rupee' => [intdiv(Money::from($bill->total)->paise(), max(1, (int) ($config['rupees_per_point'] ?? 10)) * 100), 'points'],
                    'nth_visit_free' => [0, ($visits > 0 && $visits % max(1, (int) ($config['n'] ?? 5)) === 0) ? 'free_item:'.($config['item_id'] ?? '') : null],
                    default => [0, null],
                };
                if ($rule->type === 'points_per_rupee' ? $points <= 0 : $reason === null) {
                    continue;
                }

                DB::table('loyalty_ledger')->insert([
                    'tenant_id' => $tenantId, 'customer_id' => $bill->customer_id, 'bill_id' => $bill->id,
                    'rule_id' => $rule->id, 'points' => $points, 'reason' => $reason, 'created_at' => $now,
                ]);
                $touched[$bill->customer_id] = true;
                $this->activity->log('loyalty.earned', ['points' => $points, 'rule' => $rule->type, 'reason' => $reason, 'customer_id' => $bill->customer_id], null, [
                    'tenant_id' => $tenantId, 'actor' => null,
                ]);
            }
        }

        foreach (array_keys($touched) as $customerId) {
            $this->refresh($tenantId, $customerId);
        }
    }

    public function redeem(int $tenantId, int $customerId, int $points, ?string $reason = null): int
    {
        return DB::transaction(function () use ($tenantId, $customerId, $points, $reason) {
            $balance = (int) DB::table('customers')->where('id', $customerId)->where('tenant_id', $tenantId)->lockForUpdate()->value('loyalty_points');
            if ($points > $balance) {
                throw new ApiException('insufficient_points', 'Not enough loyalty points.', 422, ['balance' => $balance]);
            }

            DB::table('loyalty_ledger')->insert([
                'tenant_id' => $tenantId, 'customer_id' => $customerId, 'points' => -$points,
                'reason' => $reason ? mb_substr($reason, 0, 120) : 'redeemed', 'created_at' => now(),
            ]);
            $this->activity->log('loyalty.redeemed', ['points' => $points, 'customer_id' => $customerId]);

            return $this->refresh($tenantId, $customerId);
        });
    }

    public function refresh(int $tenantId, int $customerId): int
    {
        $sum = (int) DB::table('loyalty_ledger')->where('tenant_id', $tenantId)->where('customer_id', $customerId)->sum('points');
        DB::table('customers')->where('id', $customerId)->where('tenant_id', $tenantId)->update(['loyalty_points' => $sum, 'updated_at' => now()]);

        return $sum;
    }
}
