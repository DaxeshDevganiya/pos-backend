<?php

namespace App\Contracts;

use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Billing\ChargeResult;
use App\Services\Billing\Mandate;

interface PaymentGateway
{
    public function name(): string;

    public function createMandate(Tenant $tenant, Plan $plan, string $cycle): Mandate;

    public function revokeMandate(string $mandateId): void;

    /** @param string $amount decimal rupees including tax, e.g. "352.82" */
    public function charge(?string $mandateId, string $amount, string $reference): ChargeResult;

    public function verifyWebhook(string $payload, ?string $signature): bool;
}
