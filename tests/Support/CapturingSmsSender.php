<?php

namespace Tests\Support;

use App\Contracts\SmsSender;

class CapturingSmsSender implements SmsSender
{
    /** @var array<int, array{phone: string, message: string}> */
    public array $sent = [];

    public function send(string $phone, string $message): void
    {
        $this->sent[] = compact('phone', 'message');
    }

    public function lastCode(): string
    {
        preg_match('/\b(\d{6})\b/', (string) end($this->sent)['message'], $m);

        return $m[1];
    }
}
