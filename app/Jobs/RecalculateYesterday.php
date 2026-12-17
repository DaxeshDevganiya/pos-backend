<?php

namespace App\Jobs;

use App\Jobs\Concerns\LogsJobRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** 2 am: rebuild yesterday's (tenant-local) daily and item summaries for every outlet, catching late syncs. */
class RecalculateYesterday implements ShouldQueue
{
    use LogsJobRun, Queueable;

    public function __construct()
    {
        $this->onQueue('reports');
    }

    public function handle(): void
    {
        $outlets = DB::table('outlets')->join('tenants', 'tenants.id', '=', 'outlets.tenant_id')
            ->where('tenants.status', 'active')->get(['outlets.id', 'outlets.tenant_id', 'tenants.timezone']);

        $this->runEach('job.recalc_summaries', $outlets, function (object $o) {
            $date = now($o->timezone)->subDay()->toDateString();
            (new UpdateDailySummaries((int) $o->tenant_id, (int) $o->id, [$date]))->handle();
            (new UpdateItemDailySales((int) $o->tenant_id, (int) $o->id, [$date]))->handle();

            return true;
        });
    }
}
