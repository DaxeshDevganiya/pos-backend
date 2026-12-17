<?php

namespace App\Services\Sms;

use App\Contracts\SmsSender;
use App\Support\Phone;
use Illuminate\Support\Facades\Log;

/** Local driver. Logs only that an SMS was sent: the body (it carries the OTP) is never written anywhere. */
class LogSmsSender implements SmsSender
{
    public function send(string $phone, string $message): void
    {
        Log::info('SMS sent', ['to' => Phone::mask($phone)]);
    }
}
