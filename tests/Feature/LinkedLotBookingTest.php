<?php

use App\Models\Appointment;
use App\Models\Department;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\Service;
use App\Models\User;
use App\Services\Crm\DossierLocation;
use App\Services\Crm\LotDossiers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 3)->setTime(8, 0));
    config(['crm.v2_enabled' => true, 'mail.delivery_enabled' => false, 'services.mapbox.token' => null]);
    Http::fake();
    Mail::fake();
    Queue::fake();
    $this->actor = User::factory()->create(['role' => 0, 'admin' => false]);
    $this->service = Service::create(['name' => 'BAR TH 145', 'type' => Service::TYPE_COFFRAC, 'average_duration_minutes' => 60]);
    Department::updateOrCreate(['code' => '75'], ['name' => 'Paris']);
    $this->tech = User::factory()->create(['role' => 2, 'admin' => false, 'day_start_time' => '08:00', 'day_end_time' => '18:00',
        'latitude' => 48.84, 'longitude' => 2.39, 'notification_mail_enabled' => false, 'notification_push_enabled' => false]);
    $this->tech->services()->attach($this->service);
    $this->tech->departments()->attach('75');
    $this->lot = Lot::create(['name' => 'Lot 1261 test', 'type' => Lot::TYPE_SAMPLE_CONTROL, 'service_id' => $this->service->id,
        'created_by' => $this->actor->id, 'sampling_percentage' => 50]);
    $attributes = ['customer_name' => 'Camille Laurent', 'address' => '12 rue Test', 'postal_code' => '75012', 'city' => 'Paris',
        'department_code' => '75', 'latitude' => 48.84, 'longitude' => 2.39, 'status' => LotAppointment::STATUS_PENDING];
    $this->first = $this->lot->appointments()->create($attributes + ['row_number' => 4]);
    $this->second = $this->lot->appointments()->create($attributes + ['row_number' => 5]);
    $this->slot = ['technician_id' => $this->tech->id, 'starts_at' => '2026-12-07T10:00:00+01:00', 'duration_minutes' => 60];
    $this->place = fn () => $this->postJson(route('planner.book.appointments.store'), $this->slot + ['lot_appointment_id' => $this->first->id]);
    $this->confirmPair = fn (string $token) => $this->postJson(route('planner.book.lots.pair'), ['token' => $token]);
    $this->actingAs($this->actor);
});

it('offers a precise adjacent row and requires separate consent for placing and moving it', function () {
    $offer = ($this->place)()->assertCreated()->assertJsonPath('linked_lot_offer.move', false)
        ->assertJsonPath('linked_lot_offer.additional', true)->json('linked_lot_offer');
    expect($this->second->fresh()->appointment_id)->toBeNull()->and(Appointment::count())->toBe(1);
    ($this->confirmPair)($offer['token'])->assertOk();
    ($this->confirmPair)($offer['token'])->assertUnprocessable();
    $anchor = $this->first->fresh()->appointment;
    $other = $this->second->fresh()->appointment;
    expect($other->id)->not->toBe($anchor->id)->and($other->starts_at->equalTo($anchor->starts_at))->toBeTrue()
        ->and($other->technician_id)->toBe($anchor->technician_id)->and(Appointment::count())->toBe(2);
    $operation = $anchor->dossierOperation;
    $url = route('v2.dossiers.appointments.reschedule', [$operation->dossier, $operation]);
    $next = $this->patchJson($url, [...$this->slot,
        'starts_at' => '2026-12-08T11:00:00+01:00', 'appointment_id' => $anchor->id,
        'version' => $operation->dossier->version, 'updated_at' => $anchor->updated_at->toIso8601String(),
    ])->assertOk()->assertJsonPath('linked_lot_offer.move', true)->json('linked_lot_offer');
    expect($other->fresh()->starts_at->equalTo($anchor->starts_at))->toBeTrue();
    ($this->confirmPair)($next['token'])->assertOk();
    expect($other->fresh()->starts_at->equalTo($anchor->fresh()->starts_at))->toBeTrue()
        ->and(Appointment::count())->toBe(2);
});

it('does not propose grouping when any source matching criterion fails', function (array $change) {
    $this->second->forceFill($change)->save();
    ($this->place)()->assertCreated()->assertJsonPath('linked_lot_offer', null);
    expect($this->second->fresh()->appointment_id)->toBeNull();
})->with([
    'address' => [['address' => '14 rue Test']],
    'beneficiary' => [['customer_name' => 'Autre Client']],
    'order' => [['row_number' => 7]],
    'unknown location' => [['latitude' => null, 'longitude' => null]],
]);

it('groups adjacent numbered surnames without overwriting their imported names', function () {
    $this->first->update(['customer_first_name' => 'Camille', 'customer_last_name' => 'Laurent 1', 'customer_name' => 'Camille Laurent 1']);
    $this->second->update(['customer_first_name' => 'Camille', 'customer_last_name' => 'Laurent 2', 'customer_name' => 'Camille Laurent 2']);
    $offer = ($this->place)()->assertCreated()->assertJsonPath('linked_lot_offer.customer', 'Camille Laurent 2')->json('linked_lot_offer');
    ($this->confirmPair)($offer['token'])->assertOk();
    expect($this->first->fresh()->customer_last_name)->toBe('Laurent 1')
        ->and($this->second->fresh()->customer_last_name)->toBe('Laurent 2')
        ->and(Appointment::count())->toBe(2);
});

it('places a single-row full-control lot and persists its already corrected CRM address', function (bool $quick) {
    $this->lot->forceFill(['type' => Lot::TYPE_FULL_CONTROL])->save();
    $this->second->delete();
    $this->first->forceFill(['address' => 'Adresse importée erronée', 'latitude' => null, 'longitude' => null])->save();
    $dossier = app(LotDossiers::class)->prepare($this->first)->dossier;
    $dossier->address = '18 rue Corrigée';
    $dossier->forceFill(['inspection_geocode' => DossierLocation::metadata($dossier, ['latitude' => 48.84, 'longitude' => 2.39])])->save();

    if ($quick) {
        $operation = $this->first->fresh()->crmOperation;
        $this->patchJson(route('v2.dossiers.appointments.reschedule', [$dossier, $operation]), [
            ...$this->slot, 'version' => $dossier->version, 'appointment_id' => null, 'updated_at' => null,
        ])->assertOk()->assertJsonPath('linked_lot_offer', null);
    } else {
        ($this->place)()->assertCreated()->assertJsonPath('linked_lot_offer', null);
    }
    $row = $this->first->fresh();
    $appointment = $row->appointment;
    expect($appointment->address)->toBe($quick ? DossierLocation::address($dossier) : '18 rue Corrigée')
        ->and($appointment->technician_id)->toBe($this->tech->id)
        ->and($row->address)->toBe('18 rue Corrigée')
        ->and($row->latitude)->toBe(48.84)
        ->and(Appointment::count())->toBe(1);
})->with(['depuis le planning' => [false], 'replacement rapide' => [true]]);

it('rejects a stale offer after the neighbor changes and never places a second visit', function () {
    $token = ($this->place)()->assertCreated()->json('linked_lot_offer.token');
    $this->actingAs(User::factory()->create(['role' => 0, 'admin' => false]));
    ($this->confirmPair)($token)->assertUnprocessable();
    $this->actingAs($this->actor);
    $this->second->update(['address' => '18 rue Test']);
    ($this->confirmPair)($token)->assertUnprocessable();
    expect(Appointment::count())->toBe(1)->and($this->second->fresh()->appointment_id)->toBeNull();
});
