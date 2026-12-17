<?php

namespace App\Jobs;

use App\Contracts\WhatsAppProvider;
use App\Models\WhatsappMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Sends one queued/failed message. A failure is recorded on the row; RetryFailedWhatsApp picks it up later. */
class SendWhatsAppMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $messageId)
    {
        $this->onQueue('whatsapp');
    }

    public function handle(WhatsAppProvider $provider): void
    {
        $message = WhatsappMessage::withoutGlobalScopes()->find($this->messageId);
        if (! $message || ! in_array($message->getRawOriginal('status'), ['queued', 'failed'], true)) {
            return;
        }

        $message->attempts++;
        try {
            $id = $provider->send($message->to_phone, $message->template, (array) $message->payload);
            $message->fill(['status' => 'sent', 'provider_msg_id' => $id, 'sent_at' => now(), 'error' => null])->save();
        } catch (Throwable $e) {
            $message->fill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 255)])->save();
        }
    }
}
