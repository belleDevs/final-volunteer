<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('idempotency_key');
            $table->string('sms_type', 48);
            $table->string('title', 120);
            $table->text('message');
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->string('status', 32);
            $table->timestamps();
            $table->unique(['organization_id', 'idempotency_key']);
        });

        Schema::create('sms_announcement_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sms_announcement_id')->constrained('sms_announcements')->cascadeOnDelete();
            $table->foreignId('volunteer_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 32);
            $table->string('failure_reason', 500)->nullable();
            $table->string('provider_message_id')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['sms_announcement_id', 'volunteer_id'], 'sms_announcement_volunteer_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_announcement_deliveries');
        Schema::dropIfExists('sms_announcements');
    }
};
