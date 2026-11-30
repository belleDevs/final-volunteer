<?php

namespace App\Support;

interface SmsTransport
{
    public function isConfigured(): bool;

    public function send(string $recipient, string $message): SmsDeliveryResult;

    public function checkStatus(string $providerMessageId): SmsStatusResult;
}
