<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppProvider;
use App\Support\Phone;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Local/dev driver: writes the message to the log (phone masked) instead of calling a provider. */
class LogWhatsAppProvider implements WhatsAppProvider
{
    public function send(string $toPhone, string $template, array $payload): string
    {
        Log::info('whatsapp.send', ['to' => Phone::mask($toPhone), 'template' => $template, 'keys' => array_keys($payload)]);

        return 'log-'.Str::uuid();
    }
}
