<?php

namespace App\Services\Billing;

use App\Contracts\PaymentGateway;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Support\Str;

/** Local/test gateway: mandates are active at once; charges succeed unless told to fail. */
class FakeGateway implements PaymentGateway
{
    /** @var array<int, string|null> queued failure reasons, consumed one per charge (null = succeed) */
    public array $queue = [];

    /** @var array<int, array{mandate: string|null, amount: string, reference: string}> */
    public array $charges = [];

    /** @var array<int, string> */
    public array $revoked = [];

    public function name(): string
    {
        return 'fake';
    }

    public function failNext(string $reason = 'insufficient_funds', int $times = 1): void
    {
        $this->queue = array_merge($this->queue, array_fill(0, $times, $reason));
    }

    public function createMandate(Tenant $tenant, Plan $plan, string $cycle): Mandate
    {
        return new Mandate('fake_mandate_'.Str::lower(Str::random(12)), 'active');
    }

    public function revokeMandate(string $mandateId): void
    {
        $this->revoked[] = $mandateId;
    }

    public function charge(?string $mandateId, string $amount, string $reference): ChargeResult
    {
        $this->charges[] = ['mandate' => $mandateId, 'amount' => $amount, 'reference' => $reference];

        if ($mandateId === null) {
            return new ChargeResult(false, null, 'no_mandate');
        }

        $failure = $this->queue ? array_shift($this->queue) : null;

        return $failure === null
            ? new ChargeResult(true, 'fake_pay_'.Str::lower(Str::random(14)))
            : new ChargeResult(false, null, $failure);
    }

    public function verifyWebhook(string $payload, ?string $signature): bool
    {
        return $signature !== null && hash_equals(self::sign($payload), $signature);
    }

    public static function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, (string) config('cafe.billing.webhook_secret'));
    }
}
