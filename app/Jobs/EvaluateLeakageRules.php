<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Checks newly synced bill_events against the tenant's leakage rules (cancel after print, excess
 * cancellations/discounts). Dispatched by sync push from Phase 7; the rules themselves are the
 * AlertEngine, built in Phase 9, so until then this job deliberately does nothing.
 */
class EvaluateLeakageRules implements ShouldQueue
{
    use Queueable;

    /** @param array<int, int> $eventIds */
    public function __construct(public readonly int $tenantId, public readonly array $eventIds)
    {
        $this->onQueue('sync');
    }

    public function handle(): void
    {
        // Phase 9: app(AlertEngine::class)->evaluateEvents($this->tenantId, $this->eventIds);
    }
}
