<?php

use App\Jobs\SendMarMobileNotification;
use App\Models\Appointment;
use App\Models\MobilePushToken;
use App\Models\User;
use App\Services\FirebaseCloudMessagingService;
use App\Services\Mobile\MobileMarChanges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($key, $private);
    config(['services.firebase.project_id' => 'test-project', 'services.firebase.service_account_json' => json_encode([
        'project_id' => 'test-project', 'client_email' => 'test@example.invalid', 'private_key' => $private,
    ])]);
    $this->tech = User::factory()->create(['role' => 2, 'admin' => false, 'notification_push_enabled' => true]);
    MobilePushToken::create(['user_id' => $this->tech->id, 'token' => 'test-device-token', 'platform' => 'android']);
    $this->appointment = new Appointment(['id' => 123, 'customer_first_name' => 'PRIVATE PERSON', 'address' => 'SECRET ADDRESS']);
    $this->appointment->id = 123;
});

it('sends generic notifications without customer data or an unhandled Android click action', function () {
    Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-oauth']), 'fcm.googleapis.com/*' => Http::response(['name' => 'delivered'])]);
    app(FirebaseCloudMessagingService::class)->sendAppointmentNotification($this->appointment, $this->tech, 'created');
    Http::assertSent(fn ($request) => str_contains($request->url(), 'fcm.googleapis.com')
        && $request['message']['data']['appointment_id'] === '123'
        && ! str_contains($request->body(), 'PRIVATE PERSON') && ! str_contains($request->body(), 'SECRET ADDRESS')
        && ! isset($request['message']['android']['notification']['click_action']));
});

it('does not discard device tokens for an incorrectly configured project', function () {
    Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-oauth']), 'fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'NOT_FOUND']], 404)]);
    app(FirebaseCloudMessagingService::class)->sendAppointmentNotification($this->appointment, $this->tech, 'created');
    expect(MobilePushToken::count())->toBe(1);
});

it('removes an explicitly unregistered FCM token', function () {
    Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-oauth']), 'fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404)]);
    app(FirebaseCloudMessagingService::class)->sendAppointmentNotification($this->appointment, $this->tech, 'created');
    expect(MobilePushToken::count())->toBe(0);
});

it('does not deliver to a deleted technician', function () {
    Http::fake();
    $this->tech->delete();
    app(FirebaseCloudMessagingService::class)->sendAppointmentNotification($this->appointment, $this->tech, 'created');
    Http::assertNothingSent();
});

it('notifies both technicians for a MAR reassignment without treating rolling windows as cancellations', function () {
    Queue::fake();
    $this->travelTo(now()->setDate(2026, 11, 27)->setTime(8, 0));
    $row = ['source_rdv_id' => 50, 'cofrac_user_id' => 10, 'starts_at_utc' => '2026-11-28T10:00:00Z', 'ends_at_utc' => '2026-11-28T11:00:00Z', 'visit_phase' => 'after_works'];
    $before = ['fingerprint' => 'test', 'generated_at' => '2026-11-27T07:00:00Z', 'window_start' => '2026-11-20T00:00:00Z', 'window_end' => '2026-12-20T00:00:00Z', 'periods' => [$row]];
    $after = [...$before, 'generated_at' => '2026-11-27T07:01:00Z', 'periods' => [[...$row, 'cofrac_user_id' => 20]]];
    $changes = app(MobileMarChanges::class);
    $changes->queue(null, $after);
    Queue::assertNothingPushed();
    $changes->queue($before, $after);
    $changes->queue($before, $after);
    Queue::assertPushed(SendMarMobileNotification::class, 2);
    Queue::assertPushed(SendMarMobileNotification::class, fn ($job) => $job->recipientId === 10 && $job->rdvId === 50);
    Queue::assertPushed(SendMarMobileNotification::class, fn ($job) => $job->recipientId === 20 && $job->rdvId === 50);
    Queue::fake();
    $changes->queue($after, [...$after, 'window_start' => '2026-11-29T00:00:00Z', 'periods' => []]);
    Queue::assertNothingPushed();
});
