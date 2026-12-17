<?php

namespace App\Jobs;

use App\Services\AlertEngine;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Checks newly synced bill_events against the tenant's leakage rules (AlertEngine). */
class EvaluateLeakageRules implements ShouldQueue
{
    use Queueable;

    /** @param array<int, int> $eventIds */
    public function __construct(public readonly int $tenantId, public readonly array $eventIds)
    {
        $this->onQueue('sync');
    }

    public function handle(AlertEngine $engine): void
    {
        $engine->evaluateEvents($this->tenantId, $this->eventIds);
    }
}
