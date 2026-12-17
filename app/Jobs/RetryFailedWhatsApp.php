<?php

namespace App\Jobs;

use App\Jobs\Concerns\LogsJobRun;
use App\Models\WhatsappMessage;
use App\Services\WhatsApp\WhatsAppChannel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every 5 min: resend failed messages (under MAX_ATTEMPTS, from the last day) and queued ones stuck > 10 min. */
class RetryFailedWhatsApp implements ShouldQueue
{
    use LogsJobRun, Queueable;

    public function __construct()
    {
        $this->onQueue('whatsapp');
    }

    public function handle(): void
    {
        $messages = WhatsappMessage::withoutGlobalScopes()->where('created_at', '>=', now()->subDay())
            ->where(fn ($q) => $q->where('status', 'failed')->where('attempts', '<', WhatsAppChannel::MAX_ATTEMPTS)
                ->orWhere(fn ($q) => $q->where('status', 'queued')->where('created_at', '<', now()->subMinutes(10))))
            ->limit(500)->pluck('id');

        $this->runEach('job.whatsapp_retry', $messages, function (int $id) {
            SendWhatsAppMessage::dispatch($id);

            return true;
        });
    }
}
