<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_announcements', function (Blueprint $table) {
            $table->unsignedInteger('accepted_count')->default(0);
            $table->unsignedInteger('delivered_count')->default(0);
        });

        Schema::table('sms_announcement_deliveries', function (Blueprint $table) {
            $table->unsignedSmallInteger('provider_http_status')->nullable();
            $table->longText('provider_response')->nullable();
            $table->string('provider_status', 100)->nullable();
            $table->unsignedSmallInteger('status_http_status')->nullable();
            $table->longText('status_response')->nullable();
            $table->string('status_error', 500)->nullable();
            $table->unsignedInteger('status_check_attempts')->default(0);
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('status_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sms_announcement_deliveries', function (Blueprint $table) {
            $table->dropColumn([
                'provider_http_status',
                'provider_response',
                'provider_status',
                'status_http_status',
                'status_response',
                'status_error',
                'status_check_attempts',
                'accepted_at',
                'delivered_at',
                'status_checked_at',
            ]);
        });

        Schema::table('sms_announcements', function (Blueprint $table) {
            $table->dropColumn(['accepted_count', 'delivered_count']);
        });
    }
};
