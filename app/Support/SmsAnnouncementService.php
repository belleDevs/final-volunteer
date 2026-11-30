<?php

namespace App\Support;

use App\Jobs\SendSmsAnnouncementDelivery;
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

    public function __construct(private readonly SmsTransport $transport) {}

    /**
     * @return array{accepted: int, queued: int, unknown: int, eligible: int, excluded: int, not_sent: int, duplicate: bool, failure_message: string}
     */
    public function send(
        User $organization,
        string $type,
        string $title,
        string $message,
        Collection $volunteers,
        string $idempotencyKey
    ): array {
        if (! isset(self::CATEGORIES[$type])) {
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

        if (! $announcement->wasRecentlyCreated) {
            return [
                'accepted' => 0,
                'queued' => 0,
                'unknown' => 0,
                'eligible' => 0,
                'excluded' => 0,
                'not_sent' => 0,
                'duplicate' => true,
                'failure_message' => 'This SMS announcement was already processed.',
            ];
        }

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

            if (! $this->transport->isConfigured()) {
                $reason = 'SMS delivery is unavailable because SMS_PROVIDER=iprog and IPROG_SMS_API_TOKEN must both be configured.';
                SmsAnnouncementDelivery::create([
                    'sms_announcement_id' => $announcement->id,
                    'volunteer_id' => $volunteer->id,
                    'status' => 'not_configured',
                    'failure_reason' => $reason,
                ]);
                $failureMessages[] = $reason;
                $notSent++;

                continue;
            }

            $delivery = SmsAnnouncementDelivery::create([
                'sms_announcement_id' => $announcement->id,
                'volunteer_id' => $volunteer->id,
                'status' => 'queued',
            ]);

            try {
                SendSmsAnnouncementDelivery::dispatch($delivery->id)
                    ->onConnection('database')
                    ->onQueue('sms');
            } catch (Throwable $exception) {
                Log::warning('SMS announcement delivery could not be queued.', [
                    'sms_announcement_id' => $announcement->id,
                    'volunteer_id' => $volunteer->id,
                    'exception' => $exception::class,
                ]);
                $delivery->update([
                    'status' => 'failed',
                    'failure_reason' => 'The SMS delivery job could not be queued.',
                ]);
                $failureMessages[] = 'The SMS delivery job could not be queued.';
                $notSent++;
            }
        }

        $this->refreshAnnouncement($announcement);
        $deliveries = $announcement->deliveries()->get();

        return [
            'accepted' => $deliveries->whereNotNull('provider_message_id')->count(),
            'queued' => $deliveries->where('status', 'queued')->count(),
            'unknown' => $deliveries->where('status', 'unknown')->count(),
            'eligible' => $eligible,
            'excluded' => $excluded,
            'not_sent' => $notSent,
            'duplicate' => false,
            'failure_message' => implode(' ', array_unique($failureMessages))
                ?: 'No selected volunteer was eligible for SMS delivery.',
        ];
    }

    public function deliverQueued(int $deliveryId): void
    {
        $delivery = SmsAnnouncementDelivery::with(['announcement.organization', 'volunteer'])->find($deliveryId);
        if (! $delivery || $delivery->status !== 'queued') {
            return;
        }

        $claimed = SmsAnnouncementDelivery::query()
            ->whereKey($deliveryId)
            ->where('status', 'queued')
            ->update(['status' => 'processing', 'updated_at' => now()]);

        if ($claimed !== 1) {
            return;
        }

        $delivery->refresh();
        $announcement = $delivery->announcement;
        $organization = $announcement->organization;
        $volunteer = $delivery->volunteer;
        $excludedStatus = $this->recipientStatus($organization, $volunteer);

        if ($excludedStatus !== null) {
            $delivery->update(['status' => $excludedStatus]);
            $this->refreshAnnouncement($announcement);

            return;
        }

        if (! $this->transport->isConfigured()) {
            $delivery->update([
                'status' => 'not_configured',
                'failure_reason' => 'SMS delivery is unavailable because SMS_PROVIDER=iprog and IPROG_SMS_API_TOKEN must both be configured.',
            ]);
            $this->refreshAnnouncement($announcement);

            return;
        }

        try {
            $deliveryResult = $this->transport->send(
                (string) PhilippineMobileNumber::toInternational($volunteer->phone),
                $announcement->title.': '.$announcement->message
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
            $this->refreshAnnouncement($announcement);

            return;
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
        }

        $delivery->update($updates);
        $this->refreshAnnouncement($announcement);
    }

    public function markQueuedDeliveryUnknown(int $deliveryId): void
    {
        $delivery = SmsAnnouncementDelivery::with('announcement')->find($deliveryId);
        if (! $delivery || ! in_array($delivery->status, ['queued', 'processing'], true)) {
            return;
        }

        $delivery->update([
            'status' => $delivery->status === 'processing' ? 'unknown' : 'failed',
            'failure_reason' => $delivery->status === 'processing'
                ? 'The SMS worker stopped while processing this delivery; do not retry automatically.'
                : 'The SMS worker could not start this delivery; it was not sent.',
        ]);
        $this->refreshAnnouncement($delivery->announcement);
    }

    private function refreshAnnouncement(SmsAnnouncement $announcement): void
    {
        $deliveries = $announcement->deliveries()->get();
        $acceptedCount = $deliveries->whereNotNull('provider_message_id')->count();
        $deliveredCount = $deliveries->where('status', 'delivered')->count();
        $queuedCount = $deliveries->whereIn('status', ['queued', 'processing'])->count();
        $pendingCount = $deliveries->whereIn('status', ['accepted', 'pending'])->count();
        $unconfirmedCount = $deliveries->where('status', 'unconfirmed')->count();

        $status = match (true) {
            $queuedCount > 0 => 'queued',
            $acceptedCount === 0 => $deliveries->contains(fn (SmsAnnouncementDelivery $delivery): bool => $delivery->status === 'unknown')
                ? 'unknown'
                : ($deliveries->contains(fn (SmsAnnouncementDelivery $delivery): bool => ! str_starts_with($delivery->status, 'excluded_'))
                    ? 'not_sent'
                    : 'no_eligible_recipients'),
            $pendingCount > 0 => 'pending_delivery',
            $deliveredCount === $acceptedCount => 'delivered',
            $deliveredCount > 0 => 'partially_delivered',
            $unconfirmedCount > 0 => 'unconfirmed',
            default => 'delivery_failed',
        };

        $announcement->update([
            'accepted_count' => $acceptedCount,
            'delivered_count' => $deliveredCount,
            'status' => $status,
        ]);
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
        if (! $volunteer->sms_notifications_enabled) {
            return 'excluded_no_consent';
        }

        return null;
    }
}
