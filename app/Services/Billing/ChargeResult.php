<?php

namespace App\Services\Billing;

final readonly class ChargeResult
{
    public function __construct(public bool $success, public ?string $paymentId = null, public ?string $failureReason = null) {}
}
