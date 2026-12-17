<?php

namespace App\Contracts;

/** Sends one WhatsApp template message; returns the provider's message id or throws on failure. */
interface WhatsAppProvider
{
    /** @param array<string, mixed> $payload */
    public function send(string $toPhone, string $template, array $payload): string;
}
