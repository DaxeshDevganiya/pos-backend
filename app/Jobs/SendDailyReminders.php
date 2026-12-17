<?php

namespace App\Jobs;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Jobs\Concerns\LogsJobRun;
use App\Services\ActivityLogger;
use App\Services\AlertEngine;
use App\Services\AlertService;
use App\Services\Entitlements;
use App\Services\WhatsApp\WhatsAppChannel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * 10 am: trial-ending reminders (3 days before, once), overrides expiring within 3 days (logged for admins),
 * overdue tabs (no payment within the rule's days) and supplier dues (SendSupplierDueReminders).
 */
class SendDailyReminders implements ShouldQueue
{
    use LogsJobRun, Queueable;

    public const TRIAL_DAYS_BEFORE = 3;

    public function __construct()
    {
        $this->onQueue('reports');
    }

    public function handle(WhatsAppChannel $whatsapp, ActivityLogger $activity, AlertService $alerts, AlertEngine $engine, Entitlements $entitlements): void
    {
        $trials = DB::table('subscriptions')->join('tenants', 'tenants.id', '=', 'subscriptions.tenant_id')
            ->where('subscriptions.status', 'trial')->whereBetween('subscriptions.trial_ends_at', [now(), now()->addDays(self::TRIAL_DAYS_BEFORE)])
            ->get(['subscriptions.id', 'subscriptions.tenant_id', 'subscriptions.trial_ends_at', 'tenants.phone']);
        $overrides = DB::table('tenant_feature_overrides')->join('features', 'features.id', '=', 'tenant_feature_overrides.feature_id')
            ->whereBetween('expires_at', [now(), now()->addDays(3)])->get(['tenant_feature_overrides.*', 'features.key']);
        $tabs = DB::table('customers')->join('tenants', 'tenants.id', '=', 'customers.tenant_id')->where('tenants.status', 'active')
            ->where('customers.tab_balance', '>', 0)->whereNull('customers.deleted_at')
            ->get(['customers.id', 'customers.tenant_id', 'customers.name', 'customers.phone', 'customers.tab_balance', 'customers.created_at']);

        $items = collect($trials)->map(fn ($r) => ['trial', $r])
            ->concat(collect($overrides)->map(fn ($r) => ['override', $r]))
            ->concat(collect($tabs)->map(fn ($r) => ['tab', $r]));

        $this->runEach('job.reminders', $items, function (array $item) use ($whatsapp, $activity, $alerts, $engine, $entitlements) {
            [$kind, $r] = $item;
            $context = ['tenant_id' => (int) $r->tenant_id, 'actor' => null];

            if ($kind === 'trial') {
                if ($whatsapp->alreadyQueued((int) $r->tenant_id, 'trial_reminder', (int) $r->id)) {
                    return false;
                }
                $whatsapp->queue((int) $r->tenant_id, $r->phone, 'trial_ending', ['ends_at' => $r->trial_ends_at], 'trial_reminder', (int) $r->id);
                $activity->log('subscription.trial_reminder', ['ends_at' => $r->trial_ends_at], null, $context);

                return true;
            }
            if ($kind === 'override') {
                $activity->log('override.expiring', ['feature' => $r->key, 'expires_at' => $r->expires_at], null, $context);

                return true;
            }

            $rule = $engine->config((int) $r->tenant_id, 'tab_overdue');
            if ($rule === null || ! $entitlements->allows((int) $r->tenant_id, 'monthly_tabs')) {
                return false;
            }
            $lastPaid = DB::table('customer_ledger')->where('customer_id', $r->id)->where('type', 'payment')->max('entry_date') ?? substr((string) $r->created_at, 0, 10);
            $days = (int) now()->startOfDay()->diffInDays($lastPaid, true);
            if ($days < (int) $rule['days']) {
                return false;
            }

            return $alerts->raise((int) $r->tenant_id, AlertType::TabOverdue, ($r->name ?: 'A customer')." owes ₹{$r->tab_balance}; no payment for {$days} days.",
                AlertSeverity::Warning, ['balance' => (string) $r->tab_balance, 'days' => $days], 'customer', (int) $r->id)->wasRecentlyCreated;
        });

        app()->call([new SendSupplierDueReminders, 'handle']);
    }
}
