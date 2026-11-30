<?php

namespace App\Support;

final readonly class SmsStatusResult
{
    public function __construct(
        public bool $successful,
        public ?string $providerStatus = null,
        public ?int $httpStatus = null,
        public ?string $responseBody = null,
        public ?string $error = null,
    ) {
    }
}
