<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'sms_notifications_enabled')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('sms_notifications_enabled')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'sms_notifications_enabled')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('sms_notifications_enabled');
            });
        }
    }
};
