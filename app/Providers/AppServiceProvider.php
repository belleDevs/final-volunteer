<?php

namespace App\Providers;

use App\Mail\Transport\GmailApiTransport;
use App\Support\IprogSmsTransport;
use App\Support\SmsTransport;
use App\Support\UnconfiguredSmsTransport;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(SmsTransport::class, function () {
            $provider = strtolower(trim((string) config('services.sms.provider', 'none')));

            if ($provider === 'iprog' && filled(config('services.sms.iprog.api_token'))) {
                return new IprogSmsTransport(
                    app(Factory::class),
                    (string) config('services.sms.iprog.api_token'),
                    (int) config('services.sms.iprog.timeout', 15),
                );
            }

            $reason = $provider === 'iprog'
                ? 'IPROG SMS is selected, but IPROG_SMS_API_TOKEN is not configured.'
                : 'No SMS provider transport is configured.';

            return new UnconfiguredSmsTransport($reason);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);

        Mail::extend('gmail_api', function (array $config): GmailApiTransport {
            return new GmailApiTransport(
                app(Factory::class),
                (string) config('services.google.gmail_client_id', ''),
                (string) config('services.google.gmail_client_secret', ''),
                (string) config('services.google.gmail_refresh_token', ''),
            );
        });
    }
}
