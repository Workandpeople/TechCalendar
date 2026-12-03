<?php

use App\Mail\MailTemplateMailable;
use App\Models\Appointment;
use App\Models\Department;
use App\Models\Dossier;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\MailTemplate;
use App\Models\Service;
use App\Models\User;
use App\Services\Crm\AppointmentEditor;
use App\Services\Crm\DossierLocation;
use App\Services\Crm\DossierMailDelivery;
use App\Services\GlobalMailConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 3)->setTime(8, 0));
    config(['crm.v2_enabled' => true, 'mail.delivery_enabled' => true, 'mail.default' => 'smtp', 'simulation.enabled' => false]);
    $this->mock(GlobalMailConfiguration::class)->allows('refresh')->andReturnNull();
    Http::preventStrayRequests();
    Mail::fake();
    Queue::fake();
    $this->actor = User::factory()->create(['role' => 0, 'admin' => false]);
    $this->template = MailTemplate::create([
        'name' => 'Confirmation BAR-TH-171', 'slug' => 'bar-th-171', 'is_active' => true,
        'subject' => 'PAC 171 le {{ appointment_date }} à {{ appointment_time }}',
        'markdown_body' => 'Votre technicien : {{ technician_name }}. {{ comment }}',
    ]);
    $this->service = Service::create(['name' => 'BAR TH 171', 'type' => Service::TYPE_COFFRAC, 'average_duration_minutes' => 60,
        'booking_confirmation_template_id' => $this->template->id]);
    Department::updateOrCreate(['code' => '75'], ['name' => 'Paris']);
    $this->tech = User::factory()->create(['role' => 2, 'admin' => false, 'first_name' => 'Camille', 'last_name' => 'Tech',
        'latitude' => 48.86, 'longitude' => 2.35, 'day_start_time' => '08:00', 'day_end_time' => '18:00',
        'notification_mail_enabled' => false, 'notification_push_enabled' => false]);
    $this->tech->services()->attach($this->service);
    $this->tech->departments()->attach('75');
    $this->dossier = Dossier::create(['reference' => 'BOOKING-EMAIL', 'last_name' => 'Test',
        'address' => '10 rue de Rivoli', 'postal_code' => '75001', 'city' => 'Paris', 'email' => 'beneficiaire@example.invalid']);
    $this->dossier->forceFill(['inspection_geocode' => DossierLocation::metadata($this->dossier, ['latitude' => 48.86, 'longitude' => 2.35])])->save();
    $this->operation = $this->dossier->operations()->create(['service_id' => $this->service->id]);
    $this->operation->forceFill(['legacy_status' => 'PRISE DE RDV'])->save();
    $this->slot = ['technician_id' => $this->tech->id, 'starts_at' => '2026-12-07T10:00:00+01:00', 'duration_minutes' => 60];
    $this->place = fn () => $this->postJson(route('planner.book.appointments.store'),
        $this->slot + ['crm_appointment_id' => 'dossier-'.$this->operation->id, 'comment' => 'Note interne confidentielle']);
    $this->actingAs($this->actor);
});

it('allows managers to select, keep and clear an active booking template', function () {
    $url = route('manager.services.update', $this->service);
    $data = ['name' => $this->service->name, 'type' => Service::TYPE_COFFRAC, 'average_duration_minutes' => 90];
    $this->get(route('manager.services'))->assertOk()->assertSee('Modèle de confirmation RDV')->assertSee($this->template->name);
    $this->put($url, $data)->assertRedirect()->assertSessionHasNoErrors();
    expect($this->service->fresh()->booking_confirmation_template_id)->toBe($this->template->id);
    $this->template->update(['is_active' => false]);
    $this->putJson($url, $data + ['booking_confirmation_template_id' => $this->template->id])->assertUnprocessable()
        ->assertJsonValidationErrors('booking_confirmation_template_id');
    $this->put($url, $data + ['booking_confirmation_template_id' => ''])->assertRedirect()->assertSessionHasNoErrors();
    expect($this->service->fresh()->booking_confirmation_template_id)->toBeNull();
    $this->template->update(['is_active' => true]);
    $this->put($url, $data + ['booking_confirmation_template_id' => $this->template->id])->assertRedirect()->assertSessionHasNoErrors();
    expect($this->service->fresh()->bookingConfirmationTemplate->is($this->template))->toBeTrue();
});

it('queues the chosen beneficiary template on a newly placed CRM appointment after commit', function () {
    DB::transaction(function () {
        ($this->place)()->assertCreated();
        Mail::assertNothingQueued();
    });

    $activity = $this->dossier->activities()->where('kind', 'mail_queued')->sole();
    expect($activity->client_visible)->toBeFalse()->and($activity->delegataire_visible)->toBeFalse();
    Mail::assertQueued(MailTemplateMailable::class, fn ($mail) => $mail->dossierMailActivityId === $activity->id
        && $mail->hasTo('beneficiaire@example.invalid') && $mail->renderedSubject === 'PAC 171 le 07/12/2026 à 10:00'
        && str_contains($mail->renderedMarkdown, 'Camille Tech') && ! str_contains($mail->renderedMarkdown, 'Note interne'));
    ($this->place)()->assertNotFound();
    Mail::assertQueuedCount(1);
    Mail::assertNothingSent();
});

it('queues a template from a sampled lot using either planning path', function (bool $quick) {
    $lot = Lot::create(['name' => 'Lot exemple', 'type' => Lot::TYPE_SAMPLE_CONTROL, 'service_id' => $this->service->id,
        'created_by' => $this->actor->id, 'sampling_percentage' => 100]);
    $row = $lot->appointments()->create(['customer_name' => 'Beneficiaire lot', 'customer_email' => 'lot@example.invalid',
        'address' => '10 rue de Rivoli', 'postal_code' => '75001', 'city' => 'Paris', 'department_code' => '75',
        'latitude' => 48.86, 'longitude' => 2.35, 'status' => LotAppointment::STATUS_PENDING]);
    if ($quick) {
        $this->post(route('planner.book.lots.appointments.dossier.prepare', $row))->assertRedirect();
        $operation = $row->fresh()->crmOperation;
        $this->patchJson(route('v2.dossiers.appointments.reschedule', [$operation->dossier, $operation]), $this->slot
            + ['version' => $operation->dossier->version, 'appointment_id' => null, 'updated_at' => null])->assertOk()->assertJsonPath('created', true);
    } else {
        $this->postJson(route('planner.book.appointments.store'), $this->slot + ['lot_appointment_id' => $row->id])->assertCreated();
    }

    Mail::assertQueued(MailTemplateMailable::class, fn ($mail) => $mail->hasTo('lot@example.invalid'));
    Mail::assertQueuedCount(1);
})->with([false, true]);

it('queues meaningful changes only and suppresses superseded or replayed confirmations', function () {
    $id = ($this->place)()->assertCreated()->json('appointment_id');
    $appointment = Appointment::findOrFail($id);
    $editor = app(AppointmentEditor::class);
    $existing = ['starts_at' => $this->slot['starts_at'], 'duration_minutes' => 60, 'address' => $appointment->address];
    $editor->update($id, $existing + ['comment' => 'Autre note interne'], $this->actor);
    Mail::assertQueuedCount(1);
    $editor->update($id, array_replace($existing, ['starts_at' => '2026-12-08T11:00:00+01:00']), $this->actor);
    $other = User::factory()->create(['role' => 2, 'admin' => false, 'first_name' => 'Alex', 'last_name' => 'Tech',
        'latitude' => 48.86, 'longitude' => 2.35, 'day_start_time' => '08:00', 'day_end_time' => '18:00']);
    $other->services()->attach($this->service);
    $editor->update($id, array_replace($existing, ['starts_at' => '2026-12-08T11:00:00+01:00', 'technician_id' => $other->id]), $this->actor);
    $mails = Mail::queued(MailTemplateMailable::class);
    expect($mails)->toHaveCount(3)->and($mails[2]->renderedSubject)->toContain('08/12/2026 à 11:00')
        ->and($mails[2]->renderedMarkdown)->toContain('Alex Tech');

    $delivery = app(DossierMailDelivery::class);
    $accepted = Mockery::mock(SentMessage::class);
    foreach ($mails->take(2) as $mail) {
        expect($delivery->deliver($mail->dossierMailActivityId, fn () => throw new LogicException('stale mail')))->toBeNull();
    }
    expect($delivery->deliver($mails[2]->dossierMailActivityId, fn () => $accepted))->toBe($accepted)
        ->and($delivery->deliver($mails[2]->dossierMailActivityId, fn () => throw new LogicException('duplicate mail')))->toBeNull();
    $this->getJson(route('v2.dossiers.mail.status', $this->dossier))->assertOk()
        ->assertJsonPath('messages.0.status', 'sent')->assertJsonPath('messages.1.status', 'blocked');
});

it('never sends when the prestation is not opted in or the beneficiary address is invalid', function (string $reason) {
    match ($reason) {
        'no template' => $this->service->update(['booking_confirmation_template_id' => null]),
        'inactive template' => $this->template->update(['is_active' => false]),
        'bad email' => $this->dossier->update(['email' => 'invalid']),
        'simulation' => config(['simulation.enabled' => true]),
    };
    ($this->place)()->assertCreated();
    Mail::assertNothingOutgoing();
    expect($this->dossier->activities()->where('kind', 'mail_queued')->exists())->toBeFalse();
})->with(['no template', 'inactive template', 'bad email', 'simulation']);

it('holds queued confirmations if booking, recipient or configuration changed', function (string $change) {
    $appointmentId = ($this->place)()->assertCreated()->json('appointment_id');
    $mail = Mail::queued(MailTemplateMailable::class)->sole();
    match ($change) {
        'appointment' => Appointment::findOrFail($appointmentId)->update(['status' => Appointment::STATUS_CANCELLED]),
        'recipient' => $this->dossier->update(['email' => 'corrected@example.invalid']),
        'template' => $this->service->update(['booking_confirmation_template_id' => null]),
        'dossier' => $this->dossier->delete(),
    };

    expect(app(DossierMailDelivery::class)->deliver($mail->dossierMailActivityId, fn () => throw new LogicException('no send')))->toBeNull();
    expect($this->dossier->activities()->findOrFail($mail->dossierMailActivityId)->changed_fields['failure_reason'])->toBe('appointment_superseded');
})->with(['appointment', 'recipient', 'template', 'dossier']);
