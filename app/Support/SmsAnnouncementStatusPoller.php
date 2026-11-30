<?php

namespace App\Support;

use App\Models\SmsAnnouncement;
use App\Models\SmsAnnouncementDelivery;
use Illuminate\Support\Facades\Log;
use Throwable;

class SmsAnnouncementStatusPoller
{
    public function __construct(private readonly SmsTransport $transport)
    {
    }

    /**
     * @return array{checked: int, delivered: int, unconfirmed: int, errors: int}
     */
    public function poll(int $limit = 50): array
    {
        $resultCounts = ['checked' => 0, 'delivered' => 0, 'unconfirmed' => 0, 'errors' => 0];
        if (!$this->transport->isConfigured()) {
            return $resultCounts;
        }

        $deliveries = SmsAnnouncementDelivery::query()
            ->whereIn('status', ['accepted', 'pending'])
            ->whereNotNull('provider_message_id')
            ->orderBy('accepted_at')
            ->limit($limit)
            ->get();
        $announcementIds = [];

        foreach ($deliveries as $delivery) {
            $announcementIds[] = $delivery->sms_announcement_id;
            try {
                $statusResult = $this->transport->checkStatus($delivery->provider_message_id);
            } catch (Throwable $exception) {
                Log::warning('SMS delivery status check failed.', [
                    'sms_announcement_delivery_id' => $delivery->id,
                    'exception' => $exception::class,
                ]);
                $delivery->update([
                    'status_check_attempts' => $delivery->status_check_attempts + 1,
                    'status_checked_at' => now(),
                    'status_error' => 'The SMS provider status request could not be completed.',
                ]);
                $resultCounts['errors']++;

                continue;
            }

            if (!$statusResult->successful) {
                $delivery->update([
                    'status_http_status' => $statusResult->httpStatus,
                    'status_response' => $statusResult->responseBody,
                    'status_error' => $statusResult->error,
                    'status_check_attempts' => $delivery->status_check_attempts + 1,
                    'status_checked_at' => now(),
                ]);
                $resultCounts['errors']++;

                continue;
            }

            $providerStatus = trim((string) $statusResult->providerStatus);
            $normalizedStatus = strtolower($providerStatus);
            $updates = [
                'provider_status' => $providerStatus,
                'status_http_status' => $statusResult->httpStatus,
                'status_response' => $statusResult->responseBody,
                'status_error' => null,
                'status_check_attempts' => $delivery->status_check_attempts + 1,
                'status_checked_at' => now(),
            ];

            if ($normalizedStatus === 'delivered') {
                $updates['status'] = 'delivered';
                $updates['delivered_at'] = now();
                $resultCounts['delivered']++;
            } elseif ($normalizedStatus === 'failed') {
                $updates['status'] = 'delivery_failed';
            } elseif ($normalizedStatus === 'completed') {
                $updates['status'] = 'unconfirmed';
                $resultCounts['unconfirmed']++;
            } else {
                $updates['status'] = 'pending';
            }

            $delivery->update($updates);
            $resultCounts['checked']++;
        }

        foreach (array_unique($announcementIds) as $announcementId) {
            $this->refreshAnnouncement((int) $announcementId);
        }

        return $resultCounts;
    }

    private function refreshAnnouncement(int $announcementId): void
    {
        $announcement = SmsAnnouncement::find($announcementId);
        if (!$announcement) {
            return;
        }

        $deliveries = $announcement->deliveries()->get();
        $acceptedCount = $deliveries->whereNotNull('provider_message_id')->count();
        $deliveredCount = $deliveries->where('status', 'delivered')->count();
        $pendingCount = $deliveries->whereIn('status', ['accepted', 'pending'])->count();
        $unconfirmedCount = $deliveries->where('status', 'unconfirmed')->count();

        $status = match (true) {
            $acceptedCount === 0 => $announcement->status,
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
}
