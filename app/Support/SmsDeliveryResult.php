<?php

namespace App\Support;

final readonly class SmsDeliveryResult
{
    public function __construct(
        public string $outcome,
        public ?string $providerMessageId = null,
        public ?int $httpStatus = null,
        public ?string $responseBody = null,
        public ?string $error = null,
    ) {
    }
}
