<?php

namespace App\Services\WhatsApp;

use App\Exceptions\ApiException;
use App\Jobs\SendWhatsAppMessage;
use App\Models\WhatsappMessage;
use App\Services\Entitlements;

/**
 * Queues a WhatsApp message: writes a `whatsapp_messages` row and sends it on the `whatsapp` queue.
 * Each message counts against the tenant's `whatsapp_msgs` limit; when the limit is used up nothing is queued.
 */
class WhatsAppChannel
{
    public const MAX_ATTEMPTS = 5;

    public function __construct(private readonly Entitlements $entitlements) {}

    /** @param array<string, mixed> $payload */
    public function queue(int $tenantId, ?string $toPhone, string $template, array $payload, ?string $refType = null, ?int $refId = null): ?WhatsappMessage
    {
        if (! $toPhone) {
            return null;
        }
        try {
            $this->entitlements->consume($tenantId, 'whatsapp_msgs');
        } catch (ApiException) {
            return null;
        }

        $message = WhatsappMessage::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId, 'to_phone' => $toPhone, 'template' => $template, 'payload' => $payload,
            'ref_type' => $refType, 'ref_id' => $refId, 'status' => 'queued',
        ]);
        SendWhatsAppMessage::dispatch($message->id)->afterCommit();

        return $message;
    }

    /** True when a message for this ref was already queued (any status). */
    public function alreadyQueued(int $tenantId, string $refType, int $refId): bool
    {
        return WhatsappMessage::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('ref_type', $refType)->where('ref_id', $refId)->exists();
    }
}
