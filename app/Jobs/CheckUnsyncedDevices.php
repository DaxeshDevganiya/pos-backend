<?php

namespace App\Jobs;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Jobs\Concerns\LogsJobRun;
use App\Services\AlertEngine;
use App\Services\AlertService;
use App\Services\Entitlements;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** Every 15 min: an active device that has not synced within the rule's hours (default 24) raises an alert once a day. */
class CheckUnsyncedDevices implements ShouldQueue
{
    use LogsJobRun, Queueable;

    public function __construct()
    {
        $this->onQueue('reports');
    }

    public function handle(AlertService $alerts, AlertEngine $engine, Entitlements $entitlements): void
    {
        $devices = DB::table('devices')->join('tenants', 'tenants.id', '=', 'devices.tenant_id')
            ->where('devices.is_active', true)->where('tenants.status', 'active')
            ->whereRaw('coalesce(devices.last_sync_at, devices.created_at) < ?', [now()->subHour()])
            ->get(['devices.id', 'devices.tenant_id', 'devices.outlet_id', 'devices.device_code', 'devices.last_sync_at', 'devices.created_at']);

        $this->runEach('job.sync_check', $devices, function (object $d) use ($alerts, $engine, $entitlements) {
            $rule = $engine->config((int) $d->tenant_id, 'unsynced_device');
            $last = $d->last_sync_at ?? $d->created_at;
            if ($rule === null || ! $entitlements->allows((int) $d->tenant_id, 'theft_alerts') || $last >= now()->subHours((int) $rule['hours'])->toDateTimeString()) {
                return false;
            }
            $alert = $alerts->raise((int) $d->tenant_id, AlertType::UnsyncedDevice, "Device {$d->device_code} has not synced since {$last}.",
                AlertSeverity::Warning, ['last_sync_at' => $d->last_sync_at], 'device', (int) $d->id, (int) $d->outlet_id);

            return $alert->wasRecentlyCreated;
        });
    }
}
