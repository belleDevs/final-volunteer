<?php

namespace App\Support;

use App\Models\SmsAnnouncement;
use App\Models\SmsAnnouncementDelivery;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SmsAnnouncementService
{
    public const CATEGORIES = [
        'recruitment' => 'Volunteer recruitment',
        'call_out' => 'Activity call-out',
        'urgent_event_cancellation' => 'Urgent event cancellation',
        'urgent_event_schedule_change' => 'Urgent event schedule change',
        'time_sensitive_task' => 'Time-sensitive task assignment',
        'important_announcement' => 'Important volunteer announcement',
    ];

    public function __construct(private readonly SmsTransport $transport)
    {
    }

    /**
     * @return array{accepted: int, unknown: int, eligible: int, excluded: int, not_sent: int, duplicate: bool, failure_message: string}
     */
    public function send(
        User $organization,
        string $type,
        string $title,
        string $message,
        Collection $volunteers,
        string $idempotencyKey
    ): array {
        if (!isset(self::CATEGORIES[$type])) {
            throw new \InvalidArgumentException('Unsupported SMS announcement type.');
        }

        $announcement = SmsAnnouncement::firstOrCreate(
            ['organization_id' => $organization->id, 'idempotency_key' => $idempotencyKey],
            [
                'sms_type' => $type,
                'title' => $title,
                'message' => $message,
                'recipient_count' => $volunteers->count(),
                'sent_count' => 0,
                'status' => 'processing',
            ]
        );

        if (!$announcement->wasRecentlyCreated) {
            return [
                'sent' => 0,
                'eligible' => 0,
                'excluded' => 0,
                'not_sent' => 0,
                'duplicate' => true,
                'failure_message' => 'This SMS announcement was already processed.',
            ];
        }

        $accepted = 0;
        $unknown = 0;
        $eligible = 0;
        $excluded = 0;
        $notSent = 0;
        $failureMessages = [];

        foreach ($volunteers as $volunteer) {
            $status = $this->recipientStatus($organization, $volunteer);
            if ($status !== null) {
                SmsAnnouncementDelivery::create([
                    'sms_announcement_id' => $announcement->id,
                    'volunteer_id' => $volunteer->id,
                    'status' => $status,
                ]);
                $excluded++;
                continue;
            }

            $eligible++;
            $delivery = SmsAnnouncementDelivery::create([
                'sms_announcement_id' => $announcement->id,
                'volunteer_id' => $volunteer->id,
                'status' => 'processing',
            ]);

            if (!$this->transport->isConfigured()) {
                $reason = 'SMS delivery is unavailable because SMS_PROVIDER=iprog and IPROG_SMS_API_TOKEN must both be configured.';
                $delivery->update(['status' => 'not_configured', 'failure_reason' => $reason]);
                $failureMessages[] = $reason;
                $notSent++;
                continue;
            }

            try {
                $deliveryResult = $this->transport->send(
                    (string) PhilippineMobileNumber::toInternational($volunteer->phone),
                    $title.': '.$message
                );
            } catch (Throwable $exception) {
                Log::warning('SMS announcement delivery failed.', [
                    'sms_announcement_id' => $announcement->id,
                    'volunteer_id' => $volunteer->id,
                    'exception' => $exception::class,
                ]);
                $delivery->update([
                    'status' => 'unknown',
                    'failure_reason' => 'The SMS provider request outcome is unknown; do not retry automatically.',
                ]);
                $failureMessages[] = 'The SMS provider request outcome is unknown; do not retry automatically.';
                $unknown++;
                $notSent++;
                continue;
            }

            $updates = [
                'status' => $deliveryResult->outcome,
                'provider_message_id' => $deliveryResult->providerMessageId,
                'provider_http_status' => $deliveryResult->httpStatus,
                'provider_response' => $deliveryResult->responseBody,
                'failure_reason' => $deliveryResult->error
                    ? Str::limit($deliveryResult->error, 500, '')
                    : null,
            ];

            if ($deliveryResult->outcome === 'accepted') {
                $updates['accepted_at'] = now();
                $accepted++;
            } elseif ($deliveryResult->outcome === 'unknown') {
                $unknown++;
            }

            $delivery->update($updates);
            if ($deliveryResult->outcome !== 'accepted') {
                $failureMessages[] = $deliveryResult->error ?: 'The SMS provider did not accept the message.';
                $notSent++;
            }
        }

        $announcement->update([
            'accepted_count' => $accepted,
            'status' => $eligible === 0
                ? 'no_eligible_recipients'
                : ($accepted > 0
                    ? ($notSent > 0 ? 'partially_accepted' : 'pending_delivery')
                    : ($unknown > 0 ? 'unknown' : 'not_sent')),
        ]);

        return [
            'accepted' => $accepted,
            'unknown' => $unknown,
            'eligible' => $eligible,
            'excluded' => $excluded,
            'not_sent' => $notSent,
            'duplicate' => false,
            'failure_message' => implode(' ', array_unique($failureMessages))
                ?: 'No selected volunteer was eligible for SMS delivery.',
        ];
    }

    private function recipientStatus(User $organization, User $volunteer): ?string
    {
        if (
            $volunteer->role !== 'volunteer'
            || $volunteer->status !== 'approved'
            || (int) $volunteer->organization_id !== (int) $organization->id
        ) {
            return 'excluded_ineligible';
        }

        $phone = trim((string) $volunteer->phone);
        if ($phone === '') {
            return 'excluded_no_mobile';
        }
        if (PhilippineMobileNumber::toInternational($phone) === null) {
            return 'excluded_invalid_mobile';
        }
        if (!$volunteer->sms_notifications_enabled) {
            return 'excluded_no_consent';
        }

        return null;
    }
}
