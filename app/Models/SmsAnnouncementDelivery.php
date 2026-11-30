<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsAnnouncementDelivery extends Model
{
    protected $fillable = [
        'sms_announcement_id',
        'volunteer_id',
        'status',
        'failure_reason',
        'provider_message_id',
        'provider_http_status',
        'provider_response',
        'provider_status',
        'status_http_status',
        'status_response',
        'status_error',
        'status_check_attempts',
        'accepted_at',
        'sent_at',
        'delivered_at',
        'status_checked_at',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'accepted_at' => 'datetime',
            'delivered_at' => 'datetime',
            'status_checked_at' => 'datetime',
        ];
    }

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(SmsAnnouncement::class, 'sms_announcement_id');
    }

    public function volunteer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'volunteer_id');
    }
}
