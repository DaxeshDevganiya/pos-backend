<?php

namespace App\Services;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Tenant;
use App\Services\WhatsApp\WhatsAppChannel;
use App\Support\TenantClock;

/**
 * Writes rows to `alerts`, de-duplicated per (type, ref, business date), and logs `alert.raised`.
 * Critical alerts go to the owner on WhatsApp at once (`alert.sent`); warnings wait for the nightly summary.
 */
class AlertService
{
    public function __construct(private readonly ActivityLogger $activity, private readonly WhatsAppChannel $whatsapp) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function raise(
        int $tenantId,
        AlertType $type,
        string $message,
        AlertSeverity $severity = AlertSeverity::Warning,
        array $data = [],
        ?string $refType = null,
        ?int $refId = null,
        ?int $outletId = null,
        ?int $userId = null,
        ?string $businessDate = null,
    ): Alert {
        $date = $businessDate ?? TenantClock::today($tenantId);

        $existing = Alert::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('type', $type)
            ->where('business_date', $date)->where('ref_type', $refType)->where('ref_id', $refId)->first();

        if ($existing) {
            return $existing;
        }

        $alert = Alert::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'type' => $type, 'severity' => $severity,
            'user_id' => $userId, 'ref_type' => $refType, 'ref_id' => $refId, 'message' => mb_substr($message, 0, 500),
            'data' => $data ?: null, 'business_date' => $date,
        ]);
        $context = ['tenant_id' => $tenantId, 'outlet_id' => $outletId, 'actor' => null];
        $this->activity->log('alert.raised', ['type' => $type->value, 'severity' => $severity->value, 'staff' => $userId, 'ref' => $refType ? "{$refType}:{$refId}" : null], $alert, $context);

        if ($severity === AlertSeverity::Critical) {
            $phone = Tenant::whereKey($tenantId)->value('phone');
            if ($this->whatsapp->queue($tenantId, $phone, 'alert_critical', ['message' => $alert->message, 'type' => $type->value], 'alert', $alert->id)) {
                $alert->forceFill(['sent_whatsapp' => true])->save();
                $this->activity->log('alert.sent', ['channel' => 'whatsapp'], $alert, $context);
            }
        }

        return $alert;
    }
}
