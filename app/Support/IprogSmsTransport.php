<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Str;

class IprogSmsTransport implements SmsTransport
{
    private const API_BASE_URL = 'https://www.iprogsms.com/api/v1';

    public function __construct(
        private readonly Factory $http,
        private readonly string $apiToken,
        private readonly int $timeout = 15,
    ) {}

    public function isConfigured(): bool
    {
        return trim($this->apiToken) !== '';
    }

    public function send(string $recipient, string $message): SmsDeliveryResult
    {
        if (! $this->isConfigured()) {
            return new SmsDeliveryResult('not_configured', error: 'IPROG_SMS_API_TOKEN is not configured.');
        }

        $phoneNumber = PhilippineMobileNumber::toInternational($recipient);
        if ($phoneNumber === null) {
            return new SmsDeliveryResult('failed', error: 'The recipient is not a valid Philippine mobile number.');
        }

        try {
            $response = $this->http
                ->acceptJson()
                ->asForm()
                ->withToken($this->apiToken)
                ->timeout($this->timeout)
                ->post(self::API_BASE_URL.'/sms_messages', [
                    'phone_number' => $phoneNumber,
                    'message' => $message,
                ]);
        } catch (ConnectionException) {
            return new SmsDeliveryResult(
                'unknown',
                error: 'The IPROG request outcome is unknown because the connection failed; do not retry automatically.'
            );
        }

        $responseBody = $response->body();
        $data = $response->json();
        $apiStatus = is_array($data) ? (string) ($data['status'] ?? '') : '';
        $messageId = is_array($data) && is_scalar($data['message_id'] ?? null)
            ? trim((string) $data['message_id'])
            : '';

        if (! $response->successful()) {
            return new SmsDeliveryResult(
                'failed',
                httpStatus: $response->status(),
                responseBody: $responseBody,
                error: $this->responseMessage($data, 'IPROG rejected the SMS request.')
            );
        }

        if ($apiStatus !== '200') {
            return new SmsDeliveryResult(
                'failed',
                httpStatus: $response->status(),
                responseBody: $responseBody,
                error: $this->responseMessage($data, 'IPROG did not accept the SMS request.')
            );
        }

        if ($messageId === '') {
            return new SmsDeliveryResult(
                'unknown',
                httpStatus: $response->status(),
                responseBody: $responseBody,
                error: 'IPROG returned success without a message_id; delivery cannot safely be retried.'
            );
        }

        return new SmsDeliveryResult(
            'accepted',
            providerMessageId: $messageId,
            httpStatus: $response->status(),
            responseBody: $responseBody,
        );
    }

    public function checkStatus(string $providerMessageId): SmsStatusResult
    {
        if (! $this->isConfigured()) {
            return new SmsStatusResult(false, error: 'IPROG_SMS_API_TOKEN is not configured.');
        }

        try {
            $response = $this->http
                ->acceptJson()
                ->withToken($this->apiToken)
                ->timeout($this->timeout)
                ->get(self::API_BASE_URL.'/sms_messages/status', [
                    'message_id' => $providerMessageId,
                ]);
        } catch (ConnectionException) {
            return new SmsStatusResult(
                false,
                error: 'The IPROG delivery-status request could not be completed.'
            );
        }

        $responseBody = $response->body();
        $data = $response->json();
        $apiStatus = is_array($data) ? (string) ($data['status'] ?? '') : '';
        $providerStatus = is_array($data) && is_scalar($data['message_status'] ?? null)
            ? trim((string) $data['message_status'])
            : '';

        if (! $response->successful() || $apiStatus !== '200' || $providerStatus === '') {
            return new SmsStatusResult(
                false,
                httpStatus: $response->status(),
                responseBody: $responseBody,
                error: $this->responseMessage($data, 'IPROG did not return a delivery status.')
            );
        }

        return new SmsStatusResult(
            true,
            providerStatus: $providerStatus,
            httpStatus: $response->status(),
            responseBody: $responseBody,
        );
    }

    private function responseMessage(mixed $data, string $fallback): string
    {
        if (is_array($data) && is_scalar($data['message'] ?? null) && trim((string) $data['message']) !== '') {
            return Str::limit(trim((string) $data['message']), 500, '');
        }

        return $fallback;
    }
}
