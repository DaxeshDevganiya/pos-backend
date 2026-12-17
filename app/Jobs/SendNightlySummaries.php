<?php

namespace App\Jobs;

use App\Jobs\Concerns\LogsJobRun;
use App\Services\ActivityLogger;
use App\Services\WhatsApp\WhatsAppChannel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Runs hourly; sends the day's summary to every tenant whose local time is in the 23:00 hour
 * (or every tenant when $force). One message per tenant per date; includes that day's warnings.
 */
class SendNightlySummaries implements ShouldQueue
{
    use LogsJobRun, Queueable;

    public function __construct(public readonly bool $force = false)
    {
        $this->onQueue('reports');
    }

    public function handle(WhatsAppChannel $whatsapp, ActivityLogger $activity): void
    {
        $tenants = DB::table('tenants')->where('status', 'active')->get(['id', 'name', 'phone', 'timezone'])
            ->filter(fn ($t) => $this->force || now($t->timezone)->hour === 23);

        $this->runEach('job.nightly_summary', $tenants, function (object $t) use ($whatsapp, $activity) {
            $date = now($t->timezone)->toDateString();
            $ref = (int) str_replace('-', '', $date);
            if ($whatsapp->alreadyQueued((int) $t->id, 'nightly_summary', $ref)) {
                return false;
            }

            $s = DB::table('daily_summaries')->where('tenant_id', $t->id)->where('business_date', $date)
                ->selectRaw('coalesce(sum(bills_count),0) bills, coalesce(sum(net_sales),0) sales, coalesce(sum(expenses),0) expenses, coalesce(sum(est_profit),0) profit, coalesce(sum(cancelled_count),0) cancelled')
                ->first();
            $warnings = DB::table('alerts')->where('tenant_id', $t->id)->where('business_date', $date)->where('severity', '!=', 'info')
                ->orderBy('id')->limit(10)->pluck('message')->all();
            $payload = ['date' => $date, 'bills' => (int) $s->bills, 'sales' => (string) $s->sales, 'expenses' => (string) $s->expenses,
                'profit' => (string) $s->profit, 'cancelled' => (int) $s->cancelled, 'alerts' => $warnings];

            if (! $whatsapp->queue((int) $t->id, $t->phone, 'nightly_summary', $payload, 'nightly_summary', $ref)) {
                return false;
            }
            $activity->log('summary.nightly_sent', ['date' => $date, 'alerts' => count($warnings)], null, ['tenant_id' => (int) $t->id, 'actor' => null]);

            return true;
        });
    }
}
