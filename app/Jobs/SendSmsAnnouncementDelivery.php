<?php

namespace App\Jobs;

use App\Support\SmsAnnouncementService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendSmsAnnouncementDelivery implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 25;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $deliveryId) {}

    public function handle(SmsAnnouncementService $service): void
    {
        $service->deliverQueued($this->deliveryId);
    }

    public function failed(?Throwable $exception): void
    {
        app(SmsAnnouncementService::class)->markQueuedDeliveryUnknown($this->deliveryId);

        Log::warning('SMS delivery job failed.', [
            'sms_announcement_delivery_id' => $this->deliveryId,
            'exception' => $exception ? $exception::class : null,
        ]);
    }
}
