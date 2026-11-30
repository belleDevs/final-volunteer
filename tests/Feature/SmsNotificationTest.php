<?php

namespace Tests\Feature;

use App\Jobs\SendSmsAnnouncementDelivery;
use App\Mail\RegistrationOtpMail;
use App\Models\Assignment;
use App\Models\Event;
use App\Models\SmsAnnouncement;
use App\Models\SmsAnnouncementDelivery;
use App\Models\User;
use App\Support\RegistrationOtp;
use App\Support\SmsDeliveryResult;
use App\Support\SmsStatusResult;
use App\Support\SmsTransport;
use App\Support\IprogSmsTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SmsNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.connections.database.driver' => 'sync']);
    }

    public function test_registration_saves_mobile_number_with_sms_disabled_by_default(): void
    {
        Mail::fake();
        config([
            'mail.default' => 'gmail_api',
            'services.google.gmail_client_id' => 'client-id',
            'services.google.gmail_client_secret' => 'client-secret',
            'services.google.gmail_refresh_token' => 'refresh-token',
        ]);
        $organization = User::factory()->create([
            'role' => 'organization',
            'status' => 'approved',
        ]);
        $form = $this->get(route('register.volunteer'));
        $registrationToken = $form->viewData('registrationToken');
        $startedAt = now()->subSeconds(5)->timestamp;

        $registrationResponse = $this->withSession(['registration_started_at.volunteer' => $startedAt])
            ->post(route('register.volunteer'), [
                'name' => 'Volunteer Example',
                'email' => 'sms-volunteer@example.com',
                'password' => 'Strong-password-123!',
                'password_confirmation' => 'Strong-password-123!',
                'organization_id' => $organization->id,
                'phone' => '09123456789',
                'registration_token' => $registrationToken,
            ])
            ->assertRedirect();
        $path = (string) parse_url((string) $registrationResponse->headers->get('Location'), PHP_URL_PATH);
        $token = basename($path);
        $pending = RegistrationOtp::get($token);
        $this->assertSame('09123456789', $pending['payload']['phone'] ?? null);

        $code = null;
        Mail::assertSent(RegistrationOtpMail::class, function (RegistrationOtpMail $mail) use (&$code): bool {
            $code = $mail->code;

            return $mail->hasTo('sms-volunteer@example.com');
        });

        $this->assertNotNull($code);

        $this->post(route('register.verify.submit', ['token' => $token]), ['code' => $code])
            ->assertRedirect(route('volunteer.dashboard'));

        $volunteer = User::where('email', 'sms-volunteer@example.com')->firstOrFail();
        $this->assertSame('09123456789', $volunteer->phone);
        $this->assertFalse($volunteer->sms_notifications_enabled);
    }

    public function test_volunteer_can_enable_and_disable_sms_without_changing_other_preferences(): void
    {
        $volunteer = User::factory()->create([
            'role' => 'volunteer',
            'status' => 'approved',
            'notification_preferences' => [
                'assignments' => true,
                'events' => false,
                'certificates' => true,
                'reminders' => false,
            ],
        ]);

        $this->actingAs($volunteer)->post(route('volunteer.settings.update'), [
            'section' => 'preferences',
            'assignments' => '1',
            'certificates' => '1',
            'sms_notifications_enabled' => '1',
        ])->assertRedirect(route('volunteer.dashboard', ['section' => 'settings']));

        $volunteer->refresh();
        $this->assertTrue($volunteer->sms_notifications_enabled);
        $this->assertSame([
            'assignments' => true,
            'events' => false,
            'certificates' => true,
            'reminders' => false,
        ], $volunteer->notification_preferences);
        $this->actingAs($volunteer)
            ->get(route('volunteer.dashboard', ['section' => 'settings']))
            ->assertOk()
            ->assertSee('Enable SMS notifications');

        $this->actingAs($volunteer)->post(route('volunteer.settings.update'), [
            'section' => 'preferences',
            'assignments' => '1',
            'certificates' => '1',
        ])->assertRedirect(route('volunteer.dashboard', ['section' => 'settings']));

        $this->assertFalse($volunteer->fresh()->sms_notifications_enabled);
    }

    public function test_changing_a_volunteer_mobile_number_requires_sms_reconsent(): void
    {
        $volunteer = User::factory()->create([
            'role' => 'volunteer',
            'phone' => '09123456789',
            'sms_notifications_enabled' => true,
        ]);

        $this->actingAs($volunteer)->from(route('profile.show'))->post(route('profile.update'), [
            'name' => $volunteer->name,
            'email' => $volunteer->email,
            'phone' => 'not-a-phone-number',
        ])->assertSessionHasErrors('phone');

        $this->actingAs($volunteer)->post(route('profile.update'), [
            'name' => $volunteer->name,
            'email' => $volunteer->email,
            'phone' => '+639123456789',
        ])->assertRedirect(route('profile.show'));

        $this->assertSame('+639123456789', $volunteer->fresh()->phone);
        $this->assertFalse($volunteer->fresh()->sms_notifications_enabled);
    }

    public function test_recruitment_sms_only_reaches_selected_consented_volunteers_with_valid_mobile_numbers(): void
    {
        $transport = $this->fakeSmsTransport();
        $organization = $this->organization();
        $eligible = $this->volunteer($organization, [
            'phone' => '09123456789',
            'sms_notifications_enabled' => true,
        ]);
        $noNumber = $this->volunteer($organization, [
            'phone' => null,
            'sms_notifications_enabled' => true,
        ]);
        $optedOut = $this->volunteer($organization, [
            'phone' => '09987654321',
            'sms_notifications_enabled' => false,
        ]);
        $notSelected = $this->volunteer($organization, [
            'phone' => '09111111111',
            'sms_notifications_enabled' => true,
        ]);

        $this->actingAs($organization)
            ->get(route('org.dashboard', ['section' => 'notifications']))
            ->assertOk()
            ->assertSee('Also send by SMS')
            ->assertSee('Opted in');

        $response = $this->actingAs($organization)->post(route('org.notifications.send'), $this->announcementData(
            [$eligible->id, $noNumber->id, $optedOut->id],
            'recruitment'
        ));

        $response->assertRedirect(route('org.dashboard', ['section' => 'notifications']))
            ->assertSessionHas('success', function (string $message): bool {
                return str_contains($message, 'IPROG accepted 1 SMS message')
                    && !str_contains($message, 'IPROG accepted 3');
            });
        $this->assertCount(1, $transport->messages);
        $this->assertSame('639123456789', $transport->messages[0]['recipient']);
        $this->assertSame(1, SmsAnnouncement::where('sms_type', 'recruitment')->firstOrFail()->accepted_count);
        $this->assertDatabaseHas('sms_announcement_deliveries', [
            'volunteer_id' => $eligible->id,
            'status' => 'accepted',
            'provider_http_status' => 200,
            'provider_response' => '{"status":200,"message_id":"test-message-1"}',
        ]);
        $this->assertDatabaseHas('sms_announcement_deliveries', [
            'volunteer_id' => $noNumber->id,
            'status' => 'excluded_no_mobile',
        ]);
        $this->assertDatabaseHas('sms_announcement_deliveries', [
            'volunteer_id' => $optedOut->id,
            'status' => 'excluded_no_consent',
        ]);
        $this->assertDatabaseMissing('sms_announcement_deliveries', ['volunteer_id' => $notSelected->id]);
        $this->assertSame(4, DB::table('notifications')->where('notifiable_type', User::class)->count());
    }

    public function test_urgent_event_announcement_is_sent_and_recorded_with_its_approved_type(): void
    {
        $transport = $this->fakeSmsTransport();
        $organization = $this->organization();
        $volunteer = $this->volunteer($organization, [
            'phone' => '+639123456789',
            'sms_notifications_enabled' => true,
        ]);

        $this->actingAs($organization)->post(route('org.notifications.send'), $this->announcementData(
            [$volunteer->id],
            'urgent_event_cancellation'
        ))->assertSessionHas('success', function (string $message): bool {
            return str_contains($message, 'IPROG accepted 1 SMS message')
                && str_contains($message, 'delivery is not confirmed yet');
        });

        $this->assertCount(1, $transport->messages);
        $this->assertDatabaseHas('sms_announcements', [
            'sms_type' => 'urgent_event_cancellation',
            'status' => 'pending_delivery',
        ]);
    }

    public function test_sms_notification_request_queues_delivery_and_worker_records_provider_acceptance(): void
    {
        Mail::fake();
        config(['queue.connections.database.driver' => 'database']);
        $transport = $this->fakeSmsTransport();
        $organization = $this->organization();
        $volunteer = $this->volunteer($organization, [
            'phone' => '09123456789',
            'sms_notifications_enabled' => true,
        ]);
        $data = $this->announcementData([$volunteer->id], 'recruitment');

        $this->actingAs($organization)->post(route('org.notifications.send'), $data)
            ->assertRedirect(route('org.dashboard', ['section' => 'notifications']))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, '1 SMS message is queued for delivery'));

        $delivery = SmsAnnouncementDelivery::firstOrFail();
        $this->assertSame('queued', $delivery->status);
        $this->assertSame(0, SmsAnnouncement::firstOrFail()->accepted_count);
        $this->assertSame([], $transport->messages);
        $this->assertDatabaseHas('jobs', ['queue' => 'sms']);

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'sms',
            '--once' => true,
            '--tries' => 1,
            '--timeout' => 25,
        ]);

        $this->assertCount(1, $transport->messages);
        $this->assertDatabaseHas('sms_announcement_deliveries', [
            'id' => $delivery->id,
            'status' => 'accepted',
            'provider_message_id' => 'test-message-1',
        ]);
        $this->assertSame(1, SmsAnnouncement::firstOrFail()->accepted_count);
    }

    public function test_queued_sms_is_excluded_if_the_volunteer_opts_out_before_delivery(): void
    {
        Queue::fake();
        $transport = $this->fakeSmsTransport();
        $organization = $this->organization();
        $volunteer = $this->volunteer($organization, [
            'phone' => '09123456789',
            'sms_notifications_enabled' => true,
        ]);

        app(\App\Support\SmsAnnouncementService::class)->send(
            $organization,
            'recruitment',
            'Community activity update',
            'Please review this volunteer announcement.',
            collect([$volunteer]),
            (string) \Illuminate\Support\Str::uuid()
        );
        $delivery = SmsAnnouncementDelivery::firstOrFail();
        $volunteer->update(['sms_notifications_enabled' => false]);

        (new SendSmsAnnouncementDelivery($delivery->id))->handle(app(\App\Support\SmsAnnouncementService::class));

        $this->assertSame([], $transport->messages);
        $this->assertDatabaseHas('sms_announcement_deliveries', [
            'id' => $delivery->id,
            'status' => 'excluded_no_consent',
        ]);
    }

    public function test_only_an_explicit_delivered_provider_status_counts_as_delivered(): void
    {
        $transport = $this->fakeSmsTransport();
        $organization = $this->organization();
        $volunteer = $this->volunteer($organization, [
            'phone' => '09123456789',
            'sms_notifications_enabled' => true,
        ]);
        app(\App\Support\SmsAnnouncementService::class)->send(
            $organization,
            'recruitment',
            'Community update',
            'Please respond soon.',
            collect([$volunteer]),
            (string) \Illuminate\Support\Str::uuid()
        );
        $transport->statusResult = new SmsStatusResult(true, 'delivered', 200, '{"message_status":"delivered"}');

        app(\App\Support\SmsAnnouncementStatusPoller::class)->poll();

        $this->assertSame(1, SmsAnnouncement::firstOrFail()->delivered_count);
        $delivery = \App\Models\SmsAnnouncementDelivery::firstOrFail();
        $this->assertSame('delivered', $delivery->status);
        $this->assertSame('delivered', $delivery->provider_status);
        $this->assertNotNull($delivery->delivered_at);
        $this->assertDatabaseHas('sms_announcement_deliveries', [
            'status' => 'delivered',
            'provider_status' => 'delivered',
        ]);
    }

    public function test_time_sensitive_task_sms_can_reach_a_volunteer_with_a_pending_assignment(): void
    {
        $transport = $this->fakeSmsTransport();
        $organization = $this->organization();
        $event = Event::create([
            'organization_id' => $organization->id,
            'title' => 'Upcoming activity',
            'description' => 'Volunteer activity.',
            'location' => 'Community center',
            'status' => 'published',
            'start_time' => now()->addDay(),
            'end_time' => now()->addDay()->addHours(2),
        ]);
        $volunteer = User::factory()->create([
            'role' => 'volunteer',
            'status' => 'approved',
            'phone' => '09123456789',
            'sms_notifications_enabled' => true,
        ]);
        Assignment::create([
            'user_id' => $volunteer->id,
            'event_id' => $event->id,
            'status' => 'pending',
        ]);

        $this->actingAs($organization)->post(route('org.notifications.send'), $this->announcementData(
            [$volunteer->id],
            'time_sensitive_task'
        ))->assertSessionHas('success', function (string $message): bool {
            return str_contains($message, 'IPROG accepted 1 SMS message');
        });

        $this->assertCount(1, $transport->messages);
        $this->assertSame($organization->id, $volunteer->fresh()->organization_id);
    }

    public function test_unconfigured_sms_provider_is_reported_without_claiming_delivery(): void
    {
        $organization = $this->organization();
        $volunteer = $this->volunteer($organization, [
            'phone' => '09123456789',
            'sms_notifications_enabled' => true,
        ]);

        $this->actingAs($organization)->post(route('org.notifications.send'), $this->announcementData(
            [$volunteer->id],
            'recruitment'
        ))->assertSessionHas('success', function (string $message): bool {
            return str_contains($message, 'SMS was not sent')
                && !str_contains($message, 'SMS sent to');
        });

        $this->assertDatabaseHas('sms_announcement_deliveries', [
            'volunteer_id' => $volunteer->id,
            'status' => 'not_configured',
        ]);
    }

    public function test_an_organization_can_reach_an_sms_eligible_volunteer_without_email(): void
    {
        $transport = $this->fakeSmsTransport();
        $organization = $this->organization();
        $volunteer = $this->volunteer($organization, [
            'email' => '',
            'phone' => '09123456789',
            'sms_notifications_enabled' => true,
        ]);

        $this->actingAs($organization)->post(route('org.notifications.send'), $this->announcementData(
            [$volunteer->id],
            'recruitment'
        ))->assertSessionHas('success', function (string $message): bool {
            return str_contains($message, 'IPROG accepted 1 SMS message');
        });

        $this->assertCount(1, $transport->messages);
    }

    public function test_sms_announcement_is_idempotent_for_a_replayed_submission(): void
    {
        $transport = $this->fakeSmsTransport();
        $organization = $this->organization();
        $volunteer = $this->volunteer($organization, [
            'phone' => '09123456789',
            'sms_notifications_enabled' => true,
        ]);
        $data = $this->announcementData([$volunteer->id], 'recruitment');

        $this->actingAs($organization)->post(route('org.notifications.send'), $data);
        $this->actingAs($organization)->post(route('org.notifications.send'), $data)
            ->assertSessionHas('success', function (string $message): bool {
                return str_contains($message, 'already processed')
                    && !str_contains($message, 'SMS sent to');
            });

        $this->assertCount(1, $transport->messages);
    }

    public function test_non_organizations_cannot_send_sms_announcements(): void
    {
        $volunteer = User::factory()->create(['role' => 'volunteer']);

        $this->actingAs($volunteer)
            ->post(route('org.notifications.send'), $this->announcementData([], 'recruitment'))
            ->assertForbidden();

        $this->assertDatabaseCount('sms_announcements', 0);
    }

    public function test_iprog_transport_sends_normalized_phone_with_bearer_auth_and_records_acceptance(): void
    {
        Http::fake([
            'www.iprogsms.com/api/v1/sms_messages' => Http::response([
                'status' => 200,
                'message_id' => 'iprog-message-123',
            ], 200),
        ]);
        $transport = new IprogSmsTransport(Http::getFacadeRoot(), 'test-token');

        $result = $transport->send('(0912) 345-6789', 'Urgent community update');

        $this->assertSame('accepted', $result->outcome);
        $this->assertSame('iprog-message-123', $result->providerMessageId);
        $this->assertSame(200, $result->httpStatus);
        Http::assertSent(function (ClientRequest $request): bool {
            return $request->url() === 'https://www.iprogsms.com/api/v1/sms_messages'
                && $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Bearer test-token')
                && $request->data() === [
                    'phone_number' => '639123456789',
                    'message' => 'Urgent community update',
                ];
        });
    }

    public function test_iprog_transport_keeps_rejected_responses_and_does_not_treat_missing_message_id_as_accepted(): void
    {
        Http::fake([
            'www.iprogsms.com/api/v1/sms_messages' => Http::sequence()
                ->push(['status' => 422, 'message' => 'Invalid number'], 422)
                ->push(['status' => 200, 'message' => 'Accepted without an ID'], 200),
        ]);
        $transport = new IprogSmsTransport(Http::getFacadeRoot(), 'test-token');

        $rejected = $transport->send('09123456789', 'Test message');
        $missingId = $transport->send('+639123456789', 'Test message');

        $this->assertSame('failed', $rejected->outcome);
        $this->assertSame(422, $rejected->httpStatus);
        $this->assertStringContainsString('Invalid number', (string) $rejected->responseBody);
        $this->assertSame('unknown', $missingId->outcome);
        $this->assertNull($missingId->providerMessageId);
    }

    public function test_iprog_transport_does_not_retry_an_ambiguous_connection_failure(): void
    {
        $requestCount = 0;
        Http::fake(function () use (&$requestCount) {
            $requestCount++;

            throw new ConnectionException('Connection timed out.');
        });
        $transport = new IprogSmsTransport(Http::getFacadeRoot(), 'test-token');

        $result = $transport->send('09123456789', 'Test message');

        $this->assertSame('unknown', $result->outcome);
        $this->assertSame(1, $requestCount);
    }

    public function test_iprog_status_checks_use_documented_endpoint_and_preserve_raw_provider_status(): void
    {
        Http::fake([
            'www.iprogsms.com/api/v1/sms_messages/status*' => Http::response([
                'status' => 200,
                'message_status' => 'pending',
            ], 200),
        ]);
        $transport = new IprogSmsTransport(Http::getFacadeRoot(), 'test-token');

        $result = $transport->checkStatus('iprog-message-123');

        $this->assertTrue($result->successful);
        $this->assertSame('pending', $result->providerStatus);
        Http::assertSent(function (ClientRequest $request): bool {
            return str_starts_with($request->url(), 'https://www.iprogsms.com/api/v1/sms_messages/status')
                && str_contains($request->url(), 'message_id=iprog-message-123')
                && $request->method() === 'GET'
                && $request->hasHeader('Authorization', 'Bearer test-token');
        });
    }

    public function test_completed_provider_status_is_not_misreported_as_delivery(): void
    {
        $transport = $this->fakeSmsTransport();
        $organization = $this->organization();
        $volunteer = $this->volunteer($organization, [
            'phone' => '09123456789',
            'sms_notifications_enabled' => true,
        ]);
        app(\App\Support\SmsAnnouncementService::class)->send(
            $organization,
            'recruitment',
            'Community update',
            'Please respond soon.',
            collect([$volunteer]),
            (string) \Illuminate\Support\Str::uuid()
        );
        $transport->statusResult = new SmsStatusResult(true, 'completed', 200, '{"message_status":"completed"}');

        $counts = app(\App\Support\SmsAnnouncementStatusPoller::class)->poll();

        $this->assertSame(1, $counts['unconfirmed']);
        $this->assertSame('unconfirmed', SmsAnnouncement::firstOrFail()->status);
        $this->assertSame(0, SmsAnnouncement::firstOrFail()->delivered_count);
        $this->assertDatabaseHas('sms_announcement_deliveries', [
            'status' => 'unconfirmed',
            'provider_status' => 'completed',
            'status_response' => '{"message_status":"completed"}',
        ]);
    }

    private function organization(): User
    {
        return User::factory()->create([
            'role' => 'organization',
            'status' => 'approved',
        ]);
    }

    private function volunteer(User $organization, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'volunteer',
            'status' => 'approved',
            'organization_id' => $organization->id,
        ], $attributes));
    }

    private function announcementData(array $recipientIds, string $smsType): array
    {
        $noticeType = match ($smsType) {
            'time_sensitive_task' => 'task',
            'important_announcement' => 'reminder',
            default => 'event',
        };

        return [
            'notice_type' => $noticeType,
            'title' => 'Community activity update',
            'message' => 'Please review this volunteer announcement.',
            'sms_notifications' => '1',
            'sms_type' => $smsType,
            'sms_recipient_ids' => $recipientIds,
            'sms_idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
        ];
    }

    private function fakeSmsTransport(): SmsTransport
    {
        $transport = new class implements SmsTransport {
            public array $messages = [];
            public ?SmsStatusResult $statusResult = null;

            public function isConfigured(): bool
            {
                return true;
            }

            public function send(string $recipient, string $message): SmsDeliveryResult
            {
                $this->messages[] = compact('recipient', 'message');

                $messageId = 'test-message-'.count($this->messages);

                return new SmsDeliveryResult(
                    'accepted',
                    $messageId,
                    200,
                    json_encode(['status' => 200, 'message_id' => $messageId], JSON_THROW_ON_ERROR)
                );
            }

            public function checkStatus(string $providerMessageId): SmsStatusResult
            {
                return $this->statusResult ?? new SmsStatusResult(true, 'pending', 200);
            }
        };

        $this->app->instance(SmsTransport::class, $transport);

        return $transport;
    }
}
