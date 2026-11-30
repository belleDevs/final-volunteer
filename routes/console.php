<?php

use App\Support\SmsAnnouncementStatusPoller;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('audit:prune')->daily();
Schedule::command('org:remind')->dailyAt('08:00');
Schedule::call(fn () => app(SmsAnnouncementStatusPoller::class)->poll())
    ->everyFiveMinutes()
    ->name('sms-delivery-status-poll')
    ->withoutOverlapping();
