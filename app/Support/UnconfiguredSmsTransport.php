<?php

namespace App\Support;

class UnconfiguredSmsTransport implements SmsTransport
{
    public function __construct(private readonly string $reason = 'No SMS provider transport is configured.')
    {
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function send(string $recipient, string $message): SmsDeliveryResult
    {
        return new SmsDeliveryResult(
            'not_configured',
            error: $this->reason
        );
    }

    public function checkStatus(string $providerMessageId): SmsStatusResult
    {
        return new SmsStatusResult(
            false,
            error: $this->reason
        );
    }
}
