<?php

namespace App\Services\Billing;

use App\Contracts\PaymentGateway;
use App\Enums\SubscriptionAutopayStatus;
use App\Enums\SubscriptionBillingCycle;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantAddonBilling;
use App\Enums\TenantAddonStatus;
use App\Enums\TenantStatus;
use App\Exceptions\ApiException;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Models\TenantAddon;
use App\Services\ActivityLogger;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Subscription state machine: trial -> active -> past_due -> expired, plus cancelled.
 * Billing (taking money for bills) is never gated by any of this: only paid features lock.
 */
class SubscriptionService
{
    public function __construct(private readonly PaymentGateway $gateway, private readonly ActivityLogger $activity) {}

    public function current(Tenant|int $tenant): Subscription
    {
        $id = $tenant instanceof Tenant ? $tenant->id : $tenant;

        return Subscription::withoutGlobalScopes()->where('tenant_id', $id)->latest('id')->first()
            ?? Subscription::create([
                'tenant_id' => $id, 'plan_id' => Plan::where('code', 'free')->value('id'),
                'status' => SubscriptionStatus::Active, 'current_period_start' => now(),
            ]);
    }

    public function startTrial(Tenant $tenant, Plan $plan, SubscriptionBillingCycle $cycle): Subscription
    {
        if ($plan->trial_days < 1 || ! $plan->is_active) {
            throw new ApiException('trial_unavailable', 'This plan has no trial.', 422);
        }

        $sub = $this->current($tenant);

        if ($sub->trial_ends_at !== null) {
            throw new ApiException('trial_used', 'The free trial has already been used.', 409);
        }
        if ($this->isPaid($sub)) {
            throw new ApiException('already_subscribed', 'You are already on a paid plan.', 409);
        }

        $mandate = $this->gateway->createMandate($tenant, $plan, $cycle->value);
        $from = $sub->plan?->code;

        $sub->update([
            'plan_id' => $plan->id, 'billing_cycle' => $cycle, 'status' => SubscriptionStatus::Trial,
            'trial_ends_at' => now()->addDays($plan->trial_days), 'current_period_start' => now(),
            'current_period_end' => now()->addDays($plan->trial_days),
            'autopay_mandate_id' => $mandate->id, 'autopay_status' => SubscriptionAutopayStatus::from($mandate->status),
        ]);

        $ctx = ['tenant_id' => $tenant->id];
        $this->activity->log('plan.autopay_mandate_created', ['gateway_id' => $mandate->id], $sub, $ctx);
        $this->activity->log('plan.trial_started', ['plan' => $plan->code, 'ends_at' => now()->addDays($plan->trial_days)->toIso8601String()], $sub, $ctx);
        $this->activity->log('plan.changed', ['from' => $from, 'to' => $plan->code, 'cycle' => $cycle->value], $sub, $ctx);

        return $sub->refresh();
    }

    /**
     * During a trial: attach/replace the AutoPay mandate. Otherwise: create a mandate and subscribe now
     * (charges the first period; 402 payment_failed if it doesn't go through).
     */
    public function setupAutopay(Tenant $tenant, Plan $plan, SubscriptionBillingCycle $cycle): Subscription
    {
        $sub = $this->current($tenant);
        $trial = $sub->status === SubscriptionStatus::Trial;
        $target = $trial ? $sub->plan : $plan;

        if ($target === null || $target->price_monthly <= 0) {
            throw new ApiException('plan_not_payable', 'Choose a paid plan.', 422);
        }

        $mandate = $this->gateway->createMandate($tenant, $target, $cycle->value);
        $this->revokeOld($sub);
        $ctx = ['tenant_id' => $tenant->id];

        if ($trial) {
            $sub->update([
                'billing_cycle' => $cycle, 'autopay_mandate_id' => $mandate->id,
                'autopay_status' => SubscriptionAutopayStatus::from($mandate->status),
            ]);
            $this->activity->log('plan.autopay_mandate_created', ['gateway_id' => $mandate->id], $sub, $ctx);

            return $sub->refresh();
        }

        $sub->update([
            'autopay_mandate_id' => $mandate->id, 'autopay_status' => SubscriptionAutopayStatus::from($mandate->status),
        ]);
        $this->activity->log('plan.autopay_mandate_created', ['gateway_id' => $mandate->id], $sub, $ctx);

        $payment = $this->charge($sub, $target, $cycle);

        if ($payment->status !== SubscriptionPaymentStatus::Paid) {
            throw new ApiException('payment_failed', 'The payment could not be completed.', 402, ['reason' => $payment->failure_reason]);
        }

        return $sub->refresh();
    }

    public function revokeAutopay(Tenant $tenant): Subscription
    {
        $sub = $this->current($tenant);
        $this->revokeOld($sub);
        $sub->update(['autopay_mandate_id' => null, 'autopay_status' => SubscriptionAutopayStatus::Revoked]);

        return $sub->refresh();
    }

    public function cancel(Tenant $tenant): Subscription
    {
        $sub = $this->current($tenant);

        if (! $this->isPaid($sub)) {
            throw new ApiException('nothing_to_cancel', 'There is no paid plan to cancel.', 409);
        }

        $this->revokeOld($sub);
        // Trial cancels at once; an active plan keeps its features until the period it paid for ends.
        $sub->update([
            'status' => SubscriptionStatus::Cancelled, 'cancelled_at' => now(),
            'autopay_mandate_id' => null, 'autopay_status' => SubscriptionAutopayStatus::Revoked,
            'current_period_end' => $sub->status === SubscriptionStatus::Trial ? now() : $sub->current_period_end,
        ]);
        $this->activity->log('plan.cancelled', ['plan' => $sub->plan?->code], $sub, ['tenant_id' => $tenant->id]);

        return $sub->refresh();
    }

    /**
     * Hourly job: charge due trials/renewals, retry failures daily, flip to past_due after the last retry,
     * and expire past_due subscriptions once the grace period is over.
     *
     * @return array{charged: int, failed: int, past_due: int, expired: int}
     */
    public function processDue(?Carbon $now = null): array
    {
        $now ??= now();
        $stats = ['charged' => 0, 'failed' => 0, 'past_due' => 0, 'expired' => 0];
        $cfg = config('cafe.billing');

        $due = Subscription::withoutGlobalScopes()->with('plan')
            ->where(fn ($q) => $q
                ->where(fn ($t) => $t->where('status', SubscriptionStatus::Trial)->where('trial_ends_at', '<=', $now))
                ->orWhere(fn ($t) => $t->where('status', SubscriptionStatus::Active)->where('current_period_end', '<=', $now))
                ->orWhere('status', SubscriptionStatus::PastDue))
            ->get();

        foreach ($due as $sub) {
            $lastFailure = SubscriptionPayment::withoutGlobalScopes()->where('subscription_id', $sub->id)
                ->where('status', SubscriptionPaymentStatus::Failed)->latest('id')->first();

            if ($sub->status === SubscriptionStatus::PastDue && $lastFailure
                && $lastFailure->created_at->copy()->addDays($cfg['grace_days'])->lte($now)) {
                $this->transition($sub, SubscriptionStatus::Expired, 'plan.expired');
                $stats['expired']++;

                continue;
            }

            if ($lastFailure && $lastFailure->created_at->copy()->addHours($cfg['retry_every_hours'])->gt($now)) {
                continue;
            }

            if (Tenant::whereKey($sub->tenant_id)->value('status') !== TenantStatus::Active || ! $sub->plan) {
                continue;
            }

            $payment = $this->charge($sub, $sub->plan, $sub->billing_cycle);

            if ($payment->status === SubscriptionPaymentStatus::Paid) {
                $stats['charged']++;

                continue;
            }

            $stats['failed']++;
            $since = $sub->status === SubscriptionStatus::Trial ? $sub->trial_ends_at : $sub->current_period_end;
            $failures = SubscriptionPayment::withoutGlobalScopes()->where('subscription_id', $sub->id)
                ->where('status', SubscriptionPaymentStatus::Failed)->where('created_at', '>=', $since)->count();

            if ($sub->status !== SubscriptionStatus::PastDue && $failures >= $cfg['max_attempts']) {
                $this->transition($sub, SubscriptionStatus::PastDue, 'plan.past_due');
                $stats['past_due']++;
            }
        }

        return $stats;
    }

    /**
     * Gateway webhook. Idempotent: replaying an event changes nothing.
     *
     * @param  array<string, mixed>  $event
     */
    public function handleWebhook(array $event): bool
    {
        $type = (string) ($event['event'] ?? '');

        if (in_array($type, ['mandate.authorized', 'mandate.revoked'], true)) {
            $sub = Subscription::withoutGlobalScopes()->where('autopay_mandate_id', $event['mandate_id'] ?? '')->latest('id')->first();

            if (! $sub) {
                return false;
            }

            $status = $type === 'mandate.authorized' ? SubscriptionAutopayStatus::Active : SubscriptionAutopayStatus::Revoked;
            if ($sub->autopay_status !== $status) {
                $sub->update(['autopay_status' => $status]);
                $type === 'mandate.revoked' && $this->activity->log('plan.autopay_mandate_revoked', ['gateway_id' => $event['mandate_id']], $sub, ['tenant_id' => $sub->tenant_id]);
            }

            return true;
        }

        $payment = SubscriptionPayment::withoutGlobalScopes()->where('gateway', $this->gateway->name())
            ->where('gateway_payment_id', $event['payment_id'] ?? '')->first();

        if (! $payment || ! in_array($type, ['payment.succeeded', 'payment.failed'], true)) {
            return false;
        }

        $sub = Subscription::withoutGlobalScopes()->with('plan')->findOrFail($payment->subscription_id);

        if ($type === 'payment.succeeded' && $payment->status !== SubscriptionPaymentStatus::Paid) {
            $payment->update(['status' => SubscriptionPaymentStatus::Paid, 'paid_at' => now(), 'failure_reason' => null]);
            $this->activate($sub, $sub->plan, $sub->billing_cycle, $payment);
        } elseif ($type === 'payment.failed' && $payment->status === SubscriptionPaymentStatus::Created) {
            $payment->update(['status' => SubscriptionPaymentStatus::Failed, 'failure_reason' => $event['reason'] ?? 'failed']);
            $this->activity->log('plan.payment_failed', ['amount' => $payment->amount, 'reason' => $payment->failure_reason], $sub, ['tenant_id' => $sub->tenant_id]);
        }

        return true;
    }

    /** @return array{0: Money, 1: Money} plan + recurring add-ons, and GST on top */
    public function amounts(int $tenantId, Plan $plan, SubscriptionBillingCycle $cycle): array
    {
        $yearly = $cycle === SubscriptionBillingCycle::Yearly;
        $amount = Money::from($yearly ? $plan->price_yearly : $plan->price_monthly);

        $addons = TenantAddon::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->whereIn('status', [TenantAddonStatus::Active, TenantAddonStatus::Trial])->get();
        foreach ($addons as $addon) {
            $due = match ($addon->billing) {
                TenantAddonBilling::Monthly => $yearly ? Money::from($addon->price)->times(12) : Money::from($addon->price),
                TenantAddonBilling::Yearly => $yearly ? Money::from($addon->price) : Money::zero(),
                default => Money::zero(),   // one_time / free are invoiced by hand
            };
            $amount = $amount->add($due);
        }

        return [$amount, $amount->percent((string) config('cafe.billing.gst_rate'))];
    }

    private function charge(Subscription $sub, Plan $plan, SubscriptionBillingCycle $cycle): SubscriptionPayment
    {
        [$amount, $tax] = $this->amounts($sub->tenant_id, $plan, $cycle);
        $start = ($sub->status === SubscriptionStatus::Active && $sub->current_period_end?->isFuture()) ? $sub->current_period_end : now();

        $payment = SubscriptionPayment::create([
            'tenant_id' => $sub->tenant_id, 'subscription_id' => $sub->id, 'amount' => $amount->toDecimal(),
            'tax_amount' => $tax->toDecimal(), 'status' => SubscriptionPaymentStatus::Created,
            'gateway' => $this->gateway->name(), 'period_start' => $start->toDateString(),
            'period_end' => $this->periodEnd($start, $cycle)->toDateString(),
        ]);

        $result = $this->gateway->charge($sub->autopay_mandate_id, $amount->add($tax)->toDecimal(), "sp_{$payment->id}");
        $ctx = ['tenant_id' => $sub->tenant_id];

        if ($result->success) {
            $payment->update(['status' => SubscriptionPaymentStatus::Paid, 'gateway_payment_id' => $result->paymentId, 'paid_at' => now()]);
            $this->activate($sub, $plan, $cycle, $payment);
        } else {
            $payment->update(['status' => SubscriptionPaymentStatus::Failed, 'failure_reason' => $result->failureReason]);
            $this->activity->log('plan.payment_failed', ['amount' => $payment->amount, 'reason' => $result->failureReason], $sub, $ctx);
        }

        return $payment;
    }

    private function activate(Subscription $sub, ?Plan $plan, SubscriptionBillingCycle $cycle, SubscriptionPayment $payment): void
    {
        $wasPlan = $sub->plan?->code;
        $wasStatus = $sub->status;
        $plan ??= $sub->plan;
        $start = $payment->period_start;

        $sub->update([
            'plan_id' => $plan->id ?? $sub->plan_id, 'billing_cycle' => $cycle, 'status' => SubscriptionStatus::Active,
            'current_period_start' => $start, 'current_period_end' => $this->periodEnd($start, $cycle),
            'cancelled_at' => null,
        ]);

        $ctx = ['tenant_id' => $sub->tenant_id];
        $this->activity->log('plan.payment_succeeded', ['amount' => $payment->amount], $sub, $ctx);
        $wasStatus !== SubscriptionStatus::Active && $this->activity->log('plan.activated', ['plan' => $plan?->code], $sub, $ctx);
        $plan && $wasPlan !== $plan->code && $this->activity->log('plan.changed', ['from' => $wasPlan, 'to' => $plan->code, 'cycle' => $cycle->value], $sub, $ctx);
    }

    private function transition(Subscription $sub, SubscriptionStatus $to, string $event): void
    {
        $sub->update(['status' => $to]);
        $this->activity->log($event, ['plan' => $sub->plan?->code], $sub, ['tenant_id' => $sub->tenant_id]);
    }

    private function revokeOld(Subscription $sub): void
    {
        if ($sub->autopay_mandate_id) {
            $this->gateway->revokeMandate($sub->autopay_mandate_id);
            $this->activity->log('plan.autopay_mandate_revoked', ['gateway_id' => $sub->autopay_mandate_id], $sub, ['tenant_id' => $sub->tenant_id]);
        }
    }

    private function isPaid(Subscription $sub): bool
    {
        return in_array($sub->status, [SubscriptionStatus::Trial, SubscriptionStatus::Active, SubscriptionStatus::PastDue], true)
            && $sub->plan !== null && $sub->plan->price_monthly > 0;
    }

    private function periodEnd(CarbonInterface $start, SubscriptionBillingCycle $cycle): CarbonInterface
    {
        return $cycle === SubscriptionBillingCycle::Yearly ? $start->copy()->addYear() : $start->copy()->addMonth();
    }
}
