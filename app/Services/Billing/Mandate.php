<?php

namespace App\Services\Billing;

final readonly class Mandate
{
    /** @param 'pending'|'active' $status */
    public function __construct(public string $id, public string $status, public ?string $authUrl = null) {}
}
