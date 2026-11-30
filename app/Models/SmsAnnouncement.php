<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SmsAnnouncement extends Model
{
    protected $fillable = [
        'organization_id',
        'idempotency_key',
        'sms_type',
        'title',
        'message',
        'recipient_count',
        'sent_count',
        'accepted_count',
        'delivered_count',
        'status',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organization_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(SmsAnnouncementDelivery::class);
    }
}
