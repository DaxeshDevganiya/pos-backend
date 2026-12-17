<?php

namespace App\Jobs;

use App\Jobs\Concerns\LogsJobRun;
use App\Services\ActivityLogger;
use App\Services\Entitlements;
use App\Services\WhatsApp\WhatsAppChannel;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * 1st of the month, 9 am: a PDF statement of last month for every tab customer with a balance
 * (tenant has monthly_tabs, customer opted in to WhatsApp), stored under statements/ and sent on WhatsApp.
 */
class SendTabStatements implements ShouldQueue
{
    use LogsJobRun, Queueable;

    public function __construct()
    {
        $this->onQueue('reports');
    }

    public function handle(Entitlements $entitlements, WhatsAppChannel $whatsapp, ActivityLogger $activity): void
    {
        $customers = DB::table('customers')->join('tenants', 'tenants.id', '=', 'customers.tenant_id')
            ->where('tenants.status', 'active')->where('customers.tab_enabled', true)->where('customers.tab_balance', '>', 0)
            ->where('customers.whatsapp_opt_in', true)->whereNull('customers.deleted_at')
            ->get(['customers.*', 'tenants.name as cafe', 'tenants.timezone']);

        $this->runEach('job.tab_statements', $customers, function (object $c) use ($entitlements, $whatsapp, $activity) {
            $from = CarbonImmutable::now($c->timezone)->subMonthNoOverflow()->startOfMonth();
            $refType = 'tab_statement:'.$from->format('Ym');
            if (! $entitlements->allows((int) $c->tenant_id, 'monthly_tabs') || $whatsapp->alreadyQueued((int) $c->tenant_id, $refType, (int) $c->id)) {
                return false;
            }

            $to = $from->endOfMonth();
            $opening = (string) DB::table('customer_ledger')->where('tenant_id', $c->tenant_id)->where('customer_id', $c->id)
                ->where('entry_date', '<', $from->toDateString())->sum('amount');
            $rows = DB::table('customer_ledger')->where('tenant_id', $c->tenant_id)->where('customer_id', $c->id)
                ->whereBetween('entry_date', [$from->toDateString(), $to->toDateString()])->orderBy('entry_date')->orderBy('id')->get();

            $path = "statements/{$c->tenant_id}/{$c->id}-{$from->format('Ym')}.pdf";
            Storage::disk('local')->put($path, Pdf::loadView('pdf.tab-statement', [
                'customer' => $c, 'from' => $from, 'to' => $to, 'opening' => $opening, 'rows' => $rows, 'balance' => (string) $c->tab_balance,
            ])->output());

            $payload = ['cafe' => $c->cafe, 'name' => $c->name, 'month' => $from->format('M Y'), 'balance' => (string) $c->tab_balance, 'pdf' => $path];
            if (! $whatsapp->queue((int) $c->tenant_id, $c->phone, 'tab_statement', $payload, $refType, (int) $c->id)) {
                return false;
            }
            $activity->log('tab.statement_sent', ['customer_id' => $c->id, 'month' => $from->format('Y-m'), 'balance' => (string) $c->tab_balance], null,
                ['tenant_id' => (int) $c->tenant_id, 'actor' => null]);

            return true;
        });
    }
}
