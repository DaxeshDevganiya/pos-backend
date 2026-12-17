<?php

namespace App\Jobs\Concerns;

use App\Services\ActivityLogger;
use Throwable;

/** Scheduled jobs log one row per run: start, end, how many things were handled, and failures (spec section 19). */
trait LogsJobRun
{
    /**
     * Runs $work once per item and logs the run under $event; one failing item does not stop the rest.
     *
     * @template T
     *
     * @param  iterable<T>  $items
     * @param  callable(T): bool  $work  returns true when the item was handled (counted)
     */
    protected function runEach(string $event, iterable $items, callable $work): int
    {
        $started = now();
        $count = $failures = 0;
        foreach ($items as $item) {
            try {
                $work($item) && $count++;
            } catch (Throwable $e) {
                $failures++;
                report($e);
            }
        }

        app(ActivityLogger::class)->log($event, [
            'started_at' => $started->toIso8601String(), 'finished_at' => now()->toIso8601String(), 'count' => $count, 'failures' => $failures,
        ], null, ['tenant_id' => null, 'actor' => null]);

        return $count;
    }
}
