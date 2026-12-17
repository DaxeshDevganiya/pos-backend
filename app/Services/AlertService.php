<?php

namespace App\Services;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Models\Alert;
use App\Support\TenantClock;

/**
 * Writes rows to `alerts`, de-duplicated per (type, ref, business date). Phase 9's AlertEngine builds the
 * rule evaluation and WhatsApp delivery on top of this; modules raise alerts through here so there is one place.
 */
class AlertService
{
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

        return Alert::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'type' => $type, 'severity' => $severity,
            'user_id' => $userId, 'ref_type' => $refType, 'ref_id' => $refId, 'message' => mb_substr($message, 0, 500),
            'data' => $data ?: null, 'business_date' => $date,
        ]);
    }
}
