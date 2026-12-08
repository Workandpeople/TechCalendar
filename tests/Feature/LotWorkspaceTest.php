<?php

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\Lot;
use App\Models\LotImportPreview;
use App\Models\Service;
use App\Models\User;
use App\Services\Crm\DossierBooking;
use App\Services\Crm\DossierBookingRecalls;
use App\Services\Crm\LotDossiers;
use App\Services\Crm\NativeAppointmentPlacement;
use App\Services\LotImportConfirmationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true, 'simulation.enabled' => false, 'mail.delivery_enabled' => false]);
    $this->travelTo(Carbon::parse('2026-12-01 09:00:00', 'Europe/Paris'));
    Http::preventStrayRequests();
    Mail::fake();
    Queue::fake();
    $this->actor = User::factory()->create(['role' => 0, 'admin' => false]);
    $this->actingAs($this->actor);
    $this->service = Service::create(['name' => 'RES EC 104', 'type' => 'COFFRAC', 'average_duration_minutes' => 60]);
    $this->lot = Lot::create(['name' => 'Lot suivi initial', 'type' => Lot::TYPE_FULL_CONTROL,
        'service_id' => $this->service->id, 'created_by' => $this->actor->id]);
    $this->row = $this->lot->appointments()->create(['customer_name' => 'Beneficiaire Lot', 'company_name' => 'Beneficiaire Lot',
        'customer_last_name' => 'MARTIN', 'customer_first_name' => 'Camille', 'customer_email' => 'test@example.invalid',
        'customer_phone' => '0600000000', 'address' => '10 rue du Test', 'postal_code' => '01560', 'city' => 'Lescheroux',
        'department_code' => '01', 'latitude' => 46.4, 'longitude' => 5.1, 'internal_reference' => 'REFERENCE-LOT-1']);
    $this->url = route('manager.lots.appointments.follow-up', $this->row);
    $this->link = fn () => app(LotDossiers::class)->ensure($this->row);
    $this->context = fn () => $this->getJson($this->url)->assertOk()->json();
    $this->saveFollowUp = fn (array $data) => $this->postJson($this->url, array_replace(
        array_intersect_key(($this->context)(), array_flip(['version', 'row_version'])), $data));
});

afterEach(function () {
    Http::assertNothingSent();
    Mail::assertNothingOutgoing();
});

it('creates every full physical lot dossier once without inventing appointments', function () {
    $linker = app(LotDossiers::class);
    $linker->syncLot($this->lot);
    $linker->syncLot($this->lot);
    $dossier = Dossier::sole();
    expect($dossier->source)->toBe('lot')->and($dossier->postal_code)->toBe('01560')
        ->and($dossier->legacy_lot_name)->toBe($this->lot->name)
        ->and($dossier->operations()->sole()->legacy_status)->toBe('PRISE DE RDV')
        ->and(Appointment::count())->toBe(0)
        ->and(app(DossierBooking::class)->pending($this->actor))->toBeEmpty();
    $this->get(route('v2.dossiers.index', ['search' => 'Beneficiaire Lot']))->assertOk()->assertSee('Beneficiaire Lot');
    $this->get(route('v2.dossiers.index', ['search' => 'REFERENCE-LOT-1']))->assertOk()->assertSee('Beneficiaire Lot');
});

it('keeps unplanned sampled and contact rows out of the CRM while retaining their follow-up', function (string $type) {
    $this->lot->update(['type' => $type]);
    app(LotDossiers::class)->syncLot($this->lot);
    ($this->saveFollowUp)(['comment' => 'Client NRP, rappeler demain.', 'recall_date' => '2026-12-02', 'recall_time' => '10:30'])
        ->assertOk()->assertJsonPath('activities.0.author', $this->actor->full_name);
    expect(Dossier::count())->toBe(0)->and($this->row->activities()->count())->toBe(1);
})->with([Lot::TYPE_SAMPLE_CONTROL, Lot::TYPE_FULL_CONTACT_CONTROL, Lot::TYPE_SAMPLE_CONTACT_CONTROL, Lot::TYPE_HYBRID_LOCATION_CONTACT]);

it('does not duplicate the lot or its CRM projection when an old confirmation is retried', function () {
    $preview = LotImportPreview::create(['uuid' => (string) Str::uuid(), 'status' => LotImportPreview::STATUS_COMPLETED,
        'name' => 'Confirmation unique', 'type' => Lot::TYPE_FULL_CONTROL, 'service_id' => $this->service->id,
        'created_by' => $this->actor->id, 'original_filename' => 'fixture.csv', 'original_file_disk' => 'local',
        'original_file_path' => 'unused.csv', 'payload' => ['appointments' => [[...$this->row->only([
            'customer_name', 'company_name', 'address', 'postal_code', 'city', 'latitude', 'longitude']), 'row_number' => 2, 'warnings' => []]]]]);
    $stale = $preview->fresh();
    $one = app(LotImportConfirmationService::class)->confirm($preview, [2]);
    $two = app(LotImportConfirmationService::class)->confirm($stale, [2]);
    expect($one->id)->toBe($two->id)->and(Dossier::count())->toBe(1)
        ->and(Lot::where('name', 'Confirmation unique')->count())->toBe(1);
});

it('reuses the imported dossier when a physical appointment is placed and preserves the previous notes', function () {
    ($this->link)();
    ($this->saveFollowUp)(['comment' => 'Client joint, disponibilité confirmée.'])->assertOk();
    $tech = User::factory()->create(['role' => 2, 'admin' => false]);
    $appointment = Appointment::forceCreate(['technician_id' => $tech->id, 'service_id' => $this->service->id,
        'created_by' => $this->actor->id, 'customer_first_name' => 'Camille', 'customer_last_name' => 'MARTIN',
        'customer_phone' => '0600000000', 'address' => '10 rue du Test, 01560 Lescheroux', 'latitude' => 46.4, 'longitude' => 5.1,
        'starts_at' => '2026-12-01 10:00:00', 'ends_at' => '2026-12-01 11:00:00', 'duration_minutes' => 60]);
    app(NativeAppointmentPlacement::class)->place($this->actor, $appointment, ['lot_appointment_id' => $this->row->id]);
    expect(Dossier::count())->toBe(1)->and($appointment->fresh()->dossier_operation_id)->toBe(Dossier::sole()->operations()->sole()->id)
        ->and($this->row->fresh()->appointment_id)->toBe($appointment->id)
        ->and(Dossier::sole()->comments()->where('body', 'Client joint, disponibilité confirmée.')->count())->toBe(1);
});

it('does not create a sampled dossier on a read and refuses CRM state changes before planning', function () {
    $this->lot->update(['type' => Lot::TYPE_SAMPLE_CONTROL]);
    ($this->context)();
    ($this->saveFollowUp)(['status' => 'cancelled'])->assertUnprocessable();
    expect(Dossier::count())->toBe(0);
});

it('reuses an exact collected Cofrac reference instead of duplicating it', function () {
    $this->row->update(['source' => 'coffrac', 'external_reference' => '16013']);
    $existing = Dossier::create(['reference' => 'CFR-16013', 'source' => 'coffrac', 'source_reference' => '16013',
        'last_name' => 'MARTIN', 'address' => '10 rue du Test', 'city' => 'Lescheroux']);
    $operation = $existing->operations()->create(['service_id' => $this->service->id]);
    expect(($this->link)()->id)->toBe($operation->id)->and(Dossier::count())->toBe(1)
        ->and($this->row->fresh()->dossier_operation_id)->toBe($operation->id);
});

it('changes the linked business status and arms the standard automatic recall from the lot', function () {
    $operation = ($this->link)();
    ($this->saveFollowUp)(['status' => 'problem', 'comment' => 'Client absent, demande un rappel.',
        'recall_date' => '2026-12-02', 'recall_time' => '10:30'])->assertOk()->assertJsonPath('status', 'problem');
    expect($operation->fresh()->booking_recall_at)->toBe('2026-12-02 10:30:00');
    $this->travelTo(Carbon::parse('2026-12-02 10:31:00', 'Europe/Paris'));
    app(DossierBookingRecalls::class)->process(apply: true);
    expect($operation->fresh()->legacy_status)->toBe('PRISE DE RDV')
        ->and($this->row->activities()->count())->toBe(1);
});

it('rejects a past recall from lot follow-up with or without a linked CRM dossier', function (bool $linked) {
    $operation = $linked ? ($this->link)() : null;
    $before = $operation?->fresh()->getAttributes();
    ($this->saveFollowUp)(['comment' => 'Client absent, demande un rappel.',
        'recall_date' => '2026-01-15', 'recall_time' => '10:00', ...($linked ? ['status' => 'problem'] : [])])
        ->assertUnprocessable()->assertJsonValidationErrors('recall_date');

    expect($this->row->activities()->count())->toBe(0)->and($operation?->fresh()->getAttributes())->toBe($before);
})->with([true, false]);

it('keeps the history append-only and rejects a stale confirmation even in the same second', function () {
    ($this->link)();
    $old = array_intersect_key(($this->context)(), array_flip(['version', 'row_version']));
    $this->postJson($this->url, $old + ['comment' => 'Premier commentaire.'])->assertOk();
    $this->postJson($this->url, $old + ['comment' => 'Tentative périmée.'])->assertUnprocessable();
    ($this->saveFollowUp)(['comment' => 'Second commentaire.'])->assertOk()->assertJsonCount(2, 'activities');
    expect($this->row->activities()->count())->toBe(2);
});

it('renames the lot and its linked CRM reference without recreating a dossier', function () {
    ($this->link)();
    $id = Dossier::sole()->id;
    $this->row->forceFill(['dossier_operation_id' => null])->saveQuietly();
    $this->patch(route('manager.lots.update', $this->lot), ['name' => 'Lot renommé', 'type' => Lot::TYPE_FULL_CONTROL,
        'service_id' => $this->service->id])->assertRedirect();
    expect(Dossier::sole()->id)->toBe($id)->and(Dossier::sole()->legacy_lot_name)->toBe('Lot renommé')
        ->and($this->lot->fresh()->name)->toBe('Lot renommé');
});

it('edits partial lot details without clearing other fields or replacing its appointment', function () {
    ($this->link)();
    $this->patchJson(route('manager.lots.appointments.update', $this->row), ['customer_phone' => '0612345678'])
        ->assertOk()->assertJsonPath('appointment.customer_phone', '0612345678');
    expect($this->row->fresh()->address)->toBe('10 rue du Test')
        ->and($this->row->fresh()->company_name)->toBe('Beneficiaire Lot')
        ->and(Dossier::sole()->phone)->toBe('0612345678')->and(Appointment::count())->toBe(0);
});

it('loads the current CRM contact values and rejects a stale lot or CRM edit snapshot', function () {
    ($this->link)();
    Dossier::sole()->update(['phone' => '0699999999']);
    $context = ($this->context)();
    expect($context['edit_values']['customer_phone'])->toBe('0699999999');
    $this->row->update(['city' => 'Autre ville']);
    $this->patchJson(route('manager.lots.appointments.update', $this->row), [
        'edit_version' => $context['edit_version'], 'dossier_version' => $context['version'], 'customer_phone' => '0611111111',
    ])->assertUnprocessable();
    expect(Dossier::sole()->phone)->toBe('0699999999');
    $context = ($this->context)();
    Dossier::sole()->increment('version');
    $this->patchJson(route('manager.lots.appointments.update', $this->row), [
        'edit_version' => $context['edit_version'], 'dossier_version' => $context['version'], 'customer_phone' => '0611111111',
    ])->assertUnprocessable();
    expect($this->row->fresh()->customer_phone)->toBe('0600000000');
});

it('returns an already planned lot to the booking queue after recall and relinks only its new reservation', function () {
    $operation = ($this->link)();
    $tech = User::factory()->create(['role' => 2, 'admin' => false]);
    $old = Appointment::forceCreate(['technician_id' => $tech->id, 'service_id' => $this->service->id,
        'created_by' => $this->actor->id, 'customer_first_name' => 'Camille', 'customer_last_name' => 'MARTIN',
        'customer_phone' => '0600000000', 'address' => '10 rue du Test', 'latitude' => 46.4, 'longitude' => 5.1,
        'starts_at' => '2026-12-01 10:00:00', 'ends_at' => '2026-12-01 11:00:00', 'duration_minutes' => 60]);
    app(NativeAppointmentPlacement::class)->place($this->actor, $old, ['lot_appointment_id' => $this->row->id]);
    ($this->saveFollowUp)(['status' => 'problem', 'comment' => 'Client NRP, rappeler demain.',
        'recall_date' => '2026-12-02', 'recall_time' => '10:30'])->assertOk();
    $this->travelTo(Carbon::parse('2026-12-02 10:31:00', 'Europe/Paris'));
    app(DossierBookingRecalls::class)->process(apply: true);
    expect(app(DossierBooking::class)->pending($this->actor))->toHaveCount(1);
    $new = $old->replicate(['dossier_operation_id']);
    $new->forceFill(['starts_at' => '2026-12-03 10:00:00', 'ends_at' => '2026-12-03 11:00:00', 'status' => Appointment::STATUS_SCHEDULED])->save();
    app(DossierBooking::class)->markPlaced($this->actor, $new, ['dossier_id' => $operation->dossier_id,
        'dossier_operation_id' => $operation->id, 'dossier_version' => Dossier::sole()->version]);
    expect($this->row->fresh()->appointment_id)->toBe($new->id)->and($old->fresh()->status)->toBe(Appointment::STATUS_PROBLEM)
        ->and(Dossier::count())->toBe(1);
});

it('audits and applies the historical local projection without reactivating deleted dossiers', function () {
    $this->artisan('lots:sync-dossiers')->assertSuccessful();
    expect(Dossier::count())->toBe(0);
    $this->artisan('lots:sync-dossiers', ['--apply' => true])->assertSuccessful();
    $this->artisan('lots:sync-dossiers', ['--apply' => true])->assertSuccessful();
    Queue::assertNothingPushed();
    expect(Dossier::count())->toBe(1);
    Dossier::sole()->delete();
    app(LotDossiers::class)->syncLot($this->lot);
    expect(Dossier::count())->toBe(0)->and(Dossier::withTrashed()->count())->toBe(1);
});

it('denies follow-up mutations to external users technicians and planning-only accounts', function (int $role) {
    $user = User::factory()->create(['role' => $role, 'admin' => false]);
    $this->actingAs($user)->getJson($this->url)->assertForbidden();
    $this->actingAs($user)->postJson($this->url, ['comment' => 'Interdit', 'row_version' => str_repeat('a', 64)])->assertForbidden();
    expect($this->row->activities()->count())->toBe(0);
})->with([1, 2, 3]);
