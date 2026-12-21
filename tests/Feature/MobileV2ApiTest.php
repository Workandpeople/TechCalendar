<?php

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\MobileAccessToken;
use App\Models\MobilePushToken;
use App\Models\Service;
use App\Models\TechnicianIncident;
use App\Models\User;
use App\Services\Mobile\MobileReviewProvisioner;
use App\Services\Mymar\MymarCalendarFeed;
use App\Services\Mymar\MymarDocuments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    $this->travelTo(now()->setDate(2026, 11, 27)->setTime(11, 0));
    Http::preventStrayRequests();
    Mail::fake();
    Queue::fake();
    Storage::fake('local');
    $this->mock(MymarCalendarFeed::class)->shouldReceive('window')->withAnyArgs()->andReturn(['events' => [], 'state' => 'disabled'])->byDefault();
    $this->tech = User::factory()->create(['role' => 2, 'admin' => false, 'must_change_password' => false]);
    $this->other = User::factory()->create(['role' => 2, 'admin' => false, 'must_change_password' => false]);
    $this->service = Service::create(['type' => 'COFRAC', 'name' => 'Visite', 'average_duration_minutes' => 60]);
    $this->dossier = Dossier::create(['reference' => 'MOBILE-V2', 'address' => 'Rue de test', 'city' => 'Paris']);
    $this->operation = $this->dossier->operations()->create(['service_id' => $this->service->id, 'legacy_status' => 'RDV ATTENTE VISITE']);
    $this->operation->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
    $this->appointment = Appointment::forceCreate([
        'dossier_operation_id' => $this->operation->id, 'technician_id' => $this->tech->id, 'service_id' => $this->service->id,
        'created_by' => $this->tech->id, 'starts_at' => '2026-11-27 10:00', 'ends_at' => '2026-11-27 11:00',
        'duration_minutes' => 60, 'address' => '12 rue de test, 75012 Paris', 'customer_first_name' => 'Mobile', 'customer_last_name' => 'Test',
        'customer_phone' => '0600000000', 'status' => 'scheduled',
        'created_at' => '2026-11-20 09:00',
    ]);
    MobileAccessToken::create(['user_id' => $this->tech->id, 'token_hash' => hash('sha256', 'mobile-v2-token'), 'name' => 'Tests']);
    $this->withHeader('Authorization', 'Bearer mobile-v2-token');
});

afterEach(fn () => Http::assertNothingSent());

it('returns the native planning without the retired connector and without another technicians appointments', function () {
    $other = $this->appointment->replicate();
    $other->forceFill(['technician_id' => $this->other->id, 'customer_last_name' => 'OTHER TECH'])->save();
    $this->getJson(route('api.mobile.planning'))->assertOk()->assertJsonCount(1, 'appointments')
        ->assertJsonPath('appointments.0.id', $this->appointment->id)->assertJsonPath('appointments.0.documents', [])
        ->assertHeader('Cache-Control', 'no-store, private')->assertDontSee('OTHER TECH');
});

it('rejects invalid or reversed mobile planning dates', function () {
    $this->getJson(route('api.mobile.planning', ['start' => 'not-a-date']))->assertUnprocessable();
    $this->getJson(route('api.mobile.planning', ['start' => '2026-11-28', 'end' => '2026-11-27']))->assertUnprocessable();
});

it('includes normalized outcomes on mobile reports but not ordinary attachments', function () {
    foreach (['free', 'report'] as $type) {
        $this->dossier->documents()->create(['name' => $type, 'path' => $type.'.pdf', 'mime_type' => 'application/pdf',
            'size' => 123, 'document_type' => $type, 'control_outcome' => 'unsatisfactory']);
    }
    $this->getJson(route('api.mobile.appointments.show', $this->appointment))->assertOk()
        ->assertJsonPath('documents.0.outcome', 'unsatisfactory')->assertJsonPath('documents.1.outcome', null);
});

it('lists and streams native documents using the bearer token without browser sessions', function () {
    $document = $this->dossier->documents()->create(['name' => 'Private plan', 'path' => 'crm/test.pdf', 'mime_type' => 'application/pdf', 'size' => 9]);
    Storage::disk('local')->put('crm/test.pdf', "%PDF-1.4\nTest\n%%EOF\n");
    $this->getJson(route('api.mobile.appointments.show', $this->appointment))->assertOk()->assertJsonCount(1, 'documents')
        ->assertJsonPath('can_upload_document', true)->assertJsonPath('can_report', true)
        ->assertJsonPath('documents.0.url', route('api.mobile.documents.download', [$this->appointment, 'dossier', $document->id]));
    $download = $this->get(route('api.mobile.documents.download', [$this->appointment, 'dossier', $document->id]))
        ->assertOk()->assertDownload()->assertHeader('Content-Type', 'application/octet-stream');
    expect($download->baseResponse)->toBeInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class)
        ->and($download->baseResponse->getFile()->getContent())->toBe("%PDF-1.4\nTest\n%%EOF\n");
    $this->appointment->update(['technician_id' => $this->other->id]);
    $this->getJson(route('api.mobile.appointments.show', $this->appointment))->assertForbidden();
    $this->getJson(route('api.mobile.documents.download', [$this->appointment, 'dossier', $document->id]))->assertForbidden();
});

it('never exposes a document from a different dossier through a guessed ID', function () {
    $other = Dossier::create(['reference' => 'OTHER-MOBILE', 'address' => 'Other street', 'city' => 'Paris']);
    $document = $other->documents()->create(['name' => 'Other private file', 'path' => 'crm/other.pdf', 'mime_type' => 'application/pdf', 'size' => 10]);
    $this->getJson(route('api.mobile.documents.download', [$this->appointment, 'dossier', $document->id]))->assertNotFound();
});

it('stores technician uploads privately in the native dossier without a connector call', function () {
    $this->postJson(route('api.mobile.appointments.documents.store', $this->appointment), [
        'document' => UploadedFile::fake()->createWithContent('plan.pdf', "%PDF-1.4\nTest\n%%EOF\n"), 'name' => 'Plan mobile',
    ])->assertCreated()->assertJsonPath('document.scope', 'Documents du dossier');
    $document = $this->dossier->documents()->sole();
    expect($document->author_id)->toBe($this->tech->id)->and($document->client_visible)->toBeFalse()->and($document->delegataire_visible)->toBeFalse();
    Storage::disk('local')->assertExists($document->path);
});

it('blocks upload and data access for revoked deleted or password-change accounts', function () {
    $this->tech->update(['must_change_password' => true]);
    $this->getJson(route('api.mobile.me'))->assertOk()->assertJsonPath('user.must_change_password', true);
    $this->getJson(route('api.mobile.planning'))->assertForbidden()->assertJsonPath('code', 'password_change_required');
    $this->tech->delete();
    $this->getJson(route('api.mobile.me'))->assertUnauthorized();
});

it('removes only the explicitly logged out device push token', function () {
    foreach (['this-phone', 'other-phone'] as $token) {
        MobilePushToken::create(['user_id' => $this->tech->id, 'token' => $token, 'platform' => 'ios']);
    }
    MobilePushToken::create(['user_id' => $this->other->id, 'token' => 'other-user-phone', 'platform' => 'ios']);
    $this->postJson(route('api.mobile.logout'), ['push_token' => 'this-phone'])->assertOk();
    expect(MobilePushToken::query()->pluck('token')->sort()->values()->all())->toBe(['other-phone', 'other-user-phone']);
});

it('submits a native on-site report with the signed visit context and preserves the business status', function () {
    $context = $this->getJson(route('api.mobile.appointments.report-context', $this->appointment))->assertOk()->json();
    $this->postJson(route('api.mobile.appointments.report', $this->appointment), [
        ...$context, 'reason' => 'absent', 'comment' => 'Personne sur place', 'photo' => UploadedFile::fake()->image('passage.jpg', 80, 60),
    ])->assertOk();
    expect(TechnicianIncident::sole()->technician_id)->toBe($this->tech->id)
        ->and($this->operation->fresh()->legacy_status)->toBe('RDV ATTENTE VISITE');
});

it('allows the old assigned technician to retain a passage proof without changing the reassigned appointment', function () {
    $context = $this->getJson(route('api.mobile.appointments.report-context', $this->appointment))->assertOk()->json();
    $this->appointment->update(['technician_id' => $this->other->id, 'starts_at' => '2026-11-28 10:00', 'ends_at' => '2026-11-28 11:00']);
    $this->postJson(route('api.mobile.appointments.report', $this->appointment), [
        ...$context, 'evidence_only' => true, 'reason' => 'absent', 'photo' => UploadedFile::fake()->image('old.jpg', 80, 60),
    ])->assertOk()->assertJsonPath('evidence_only', true);
    expect($this->appointment->fresh()->technician_id)->toBe($this->other->id)
        ->and($this->appointment->fresh()->starts_at->toDateString())->toBe('2026-11-28');
});

it('isolates the store review account from all real records even if an appointment is accidentally assigned to it', function () {
    config(['crm.mobile_review_user_id' => $this->tech->id]);
    $this->getJson(route('api.mobile.planning'))->assertOk()->assertJsonPath('demo', true)->assertJsonCount(2, 'appointments')
        ->assertDontSee('Mobile Test');
    $this->getJson(route('api.mobile.appointments.show', $this->appointment))->assertForbidden();
    $this->getJson(route('api.mobile.mar.show', 1))->assertForbidden();
    $this->postJson(route('api.mobile.push-tokens.store'), ['token' => 'demo-device', 'platform' => 'ios'])->assertForbidden();
    $this->getJson(route('api.mobile.review.details', 900000001))->assertOk()->assertJsonCount(1, 'documents');
    $this->get(route('api.mobile.review.document', 900000001))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->postJson(route('api.mobile.review.report', 900000001), ['request_id' => (string) Str::uuid(),
        'reason' => 'absent', 'photo' => UploadedFile::fake()->image('demo.jpg', 80, 60)])->assertOk();
    $this->actingAs($this->tech)->get(route('tech.planning'))->assertForbidden();
    expect(TechnicianIncident::count())->toBe(0);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('denies synthetic review routes to ordinary technicians', function () {
    $this->getJson(route('api.mobile.review.details', 900000001))->assertForbidden();
});

it('returns bearer-protected MAR document links without exposing a browser-session route', function () {
    $this->mock(MymarDocuments::class)->shouldReceive('catalogue')
        ->once()->withArgs(fn ($actor, $id) => $actor->id === $this->tech->id && $id === 42)
        ->andReturn(['documents' => [['id' => 7, 'name' => 'Devis.pdf']]]);
    $this->getJson(route('api.mobile.mar.show', 42))->assertOk()->assertJsonCount(1, 'documents')
        ->assertJsonPath('documents.0.url', route('api.mobile.mar.documents.download', [42, 7]))
        ->assertJsonPath('can_upload_document', false);
});

it('keeps MAR authorization failures instead of reporting them as a synchronization outage', function () {
    $this->mock(MymarDocuments::class)->shouldReceive('catalogue')
        ->once()->andThrow(new AccessDeniedHttpException);
    $this->getJson(route('api.mobile.mar.show', 42))->assertForbidden();
});

it('provisions an idempotent least-privilege review identity and never takes over an existing account', function () {
    app('hash')->driver('bcrypt')->setRounds(12);
    $account = ['email' => 'techcalendar-review@geniuscontrole.invalid', 'password_hash' => password_hash('test-only-review-password', PASSWORD_BCRYPT, ['cost' => 12])];
    $provisioner = app(MobileReviewProvisioner::class);
    $review = $provisioner->apply($account);
    expect($review->role)->toBe(2)->and($review->admin)->toBeFalse()->and($review->notification_mail_enabled)->toBeFalse()
        ->and($review->notification_push_enabled)->toBeFalse()->and((int) config('crm.mobile_review_user_id'))->toBe($review->id);
    expect($provisioner->apply($account)->id)->toBe($review->id);
    $review->delete();
    expect(fn () => $provisioner->apply($account))->toThrow(RuntimeException::class, 'mobile.review_identity_conflict');
});

it('paginates a large document catalogue instead of silently hiding files beyond the first page', function () {
    for ($index = 1; $index <= 31; $index++) {
        $this->dossier->documents()->create(['name' => 'Document '.$index, 'path' => 'crm/'.$index.'.pdf', 'mime_type' => 'application/pdf', 'size' => 10]);
    }
    $first = $this->getJson(route('api.mobile.appointments.show', $this->appointment))->assertOk()->assertJsonCount(30, 'documents');
    $path = $first->json('next_document_path');
    expect($path)->toContain('documents_page=2');
    $this->getJson('/api'.$path)->assertOk()->assertJsonCount(1, 'documents')->assertJsonPath('next_document_path', null);
});
