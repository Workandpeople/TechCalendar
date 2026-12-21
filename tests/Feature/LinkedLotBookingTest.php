<?php

use App\Models\Appointment;
use App\Models\Department;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\Service;
use App\Models\User;
use App\Services\Crm\DossierMapPreview;
use App\Services\Crm\DossierLocation;
use App\Services\Crm\DossierWorkflow;
use App\Services\Crm\LotDossiers;
use App\Services\LotImportLocation;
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

it('offers a scheduled twin from every edit entry point and updates it only after confirmation', function (string $entryPoint) {
    $initial = ($this->place)()->assertCreated()->json('linked_lot_offer.token');
    ($this->confirmPair)($initial)->assertOk();
    $anchor = $this->first->fresh()->appointment;
    $neighbor = $this->second->fresh()->appointment;
    $operation = $anchor->dossierOperation;
    $newTech = User::factory()->create(['role' => 2, 'admin' => false, 'day_start_time' => '08:00', 'day_end_time' => '18:00',
        'latitude' => 48.84, 'longitude' => 2.39, 'notification_mail_enabled' => false, 'notification_push_enabled' => false]);
    $newTech->services()->attach($this->service);
    $newTech->departments()->attach('75');
    $assignment = ['technician_id' => $newTech->id, 'updated_at' => $anchor->updated_at->toIso8601String()];
    $slot = [...$assignment, 'starts_at' => '2026-12-08T11:15:00+01:00', 'duration_minutes' => 55];

    $response = match ($entryPoint) {
        'details' => $this->patchJson(route('planner.tracking.appointments.details', $anchor), $slot + $anchor->only(['address', 'latitude', 'longitude'])),
        'planning assignment' => $this->patchJson(route('planner.tracking.appointments.technician', $anchor), $assignment),
        'dossier assignment' => $this->patchJson(route('v2.dossiers.appointments.technician', [$operation->dossier, $anchor]),
            $assignment + ['version' => $operation->dossier->version]),
        'quick reschedule' => $this->patchJson(route('v2.dossiers.appointments.reschedule', [$operation->dossier, $operation]),
            $slot + ['appointment_id' => $anchor->id, 'version' => $operation->dossier->version]),
    };
    $offer = $response->assertOk()->assertJsonPath('linked_lot_offer.move', true)->json('linked_lot_offer');
    expect($anchor->fresh()->technician_id)->toBe($newTech->id)
        ->and($neighbor->fresh()->technician_id)->toBe($this->tech->id)
        ->and($neighbor->fresh()->starts_at->equalTo($neighbor->starts_at))->toBeTrue();

    ($this->confirmPair)($offer['token'])->assertOk()->assertJsonPath('appointment_id', $neighbor->id);
    $anchor->refresh();
    $neighbor->refresh();
    expect($neighbor->technician_id)->toBe($newTech->id)
        ->and($neighbor->starts_at->equalTo($anchor->starts_at))->toBeTrue()
        ->and($neighbor->starts_at->format('d/m/Y H:i'))->toBe(in_array($entryPoint, ['details', 'quick reschedule'], true) ? '08/12/2026 11:15' : '07/12/2026 10:00')
        ->and($neighbor->duration_minutes)->toBe(60)
        ->and(Appointment::count())->toBe(2);
})->with(['details', 'planning assignment', 'dossier assignment', 'quick reschedule']);

it('uses the verified lot coordinates for a prepared neighboring fiche without recalculating the address', function () {
    $neighbor = app(LotDossiers::class)->prepare($this->second);
    $neighbor->dossier->forceFill(['inspection_geocode' => null])->save();
    $token = ($this->place)()->assertCreated()->json('linked_lot_offer.token');
    $this->mock(DossierMapPreview::class)->shouldNotReceive('coordinates');
    ($this->confirmPair)($token)->assertOk();

    expect(Appointment::count())->toBe(2)
        ->and($this->second->fresh()->appointment->latitude)->toBe($this->second->latitude);
});

it('offers the linked neighbor when the first fiche is placed from the CRM instead of the lot list', function () {
    $operation = app(LotDossiers::class)->prepare($this->first);
    $operation->forceFill(['source' => 'coffrac', 'source_reference' => 'legacy-fixture'])->save();
    $response = $this->postJson(route('planner.book.appointments.store'), $this->slot + ['crm_appointment_id' => 'dossier-'.$operation->id])
        ->assertCreated()->assertJsonPath('linked_lot_offer.move', false);
    ($this->confirmPair)($response->json('linked_lot_offer.token'))->assertOk();

    expect(Appointment::count())->toBe(2)->and($this->first->fresh()->appointment_id)->toBe($response->json('appointment_id'))
        ->and($this->second->fresh()->appointment->starts_at->equalTo($this->first->fresh()->appointment->starts_at))->toBeTrue();
});

it('offers the same state to a uniquely matched neighbor without applying it before confirmation', function (bool $stale) {
    $source = app(LotDossiers::class)->prepare($this->first);
    $target = app(LotDossiers::class)->prepare($this->second);
    $url = route('v2.dossiers.operations.status', [$source->dossier_id, $source]);
    $this->patch($url, ['version' => $source->dossier->version, 'status' => 'problem'])
        ->assertRedirect()->assertSessionHas('linked_lot_status');
    $offer = session('linked_lot_status');
    expect($source->fresh()->legacy_status)->toBe('Problème rendez- vous')
        ->and($target->fresh()->legacy_status)->toBe('PRISE DE RDV');

    if ($stale) {
        $target->dossier->increment('version');
    }
    $response = $this->postJson(route('v2.dossiers.operations.linked-status', [$source->dossier_id, $source]), ['token' => $offer['token']]);
    if ($stale) {
        $response->assertUnprocessable();
        expect($target->fresh()->legacy_status)->toBe('PRISE DE RDV');
    } else {
        $response->assertRedirect();
        expect($target->fresh()->legacy_status)->toBe('Problème rendez- vous');
    }
    expect(Appointment::count())->toBe(0);
})->with([false, true]);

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

it('allows an identical numbered street or named site to be grouped when only the commune was geocoded', function (string $address, ?string $neighborAddress) {
    foreach ([$this->first, $this->second] as $index => $row) {
        $surname = 'Laurent '.($index + 1);
        $row->address = $index === 0 ? $address : ($neighborAddress ?? $address);
        $row->update(['customer_first_name' => 'Camille', 'customer_last_name' => $surname, 'customer_name' => 'Camille '.$surname,
            'raw_payload' => ['location_review' => LotImportLocation::review('city', $row->getAttributes(), $this->actor->id)]]);
    }

    $offer = ($this->place)()->assertCreated()->assertJsonPath('linked_lot_offer.location_warning', LotImportLocation::CITY_WARNING)
        ->json('linked_lot_offer');
    expect(Appointment::count())->toBe(1);
    ($this->confirmPair)($offer['token'])->assertOk();
    $first = $this->first->fresh()->appointment;
    $second = $this->second->fresh()->appointment;
    expect($second->starts_at->equalTo($first->starts_at))->toBeTrue()
        ->and($second->technician_id)->toBe($first->technician_id)
        ->and(data_get($second->external_payload, 'location_precision'))->toBe('city');

    $operation = $first->dossierOperation;
    $next = $this->patchJson(route('v2.dossiers.appointments.reschedule', [$operation->dossier, $operation]), [
        ...$this->slot, 'starts_at' => '2026-12-08T11:00:00+01:00',
        'appointment_id' => $first->id, 'version' => $operation->dossier->version,
        'updated_at' => $first->updated_at->toIso8601String(),
    ])->assertOk()->assertJsonPath('linked_lot_offer.move', true)->json('linked_lot_offer');
    ($this->confirmPair)($next['token'])->assertOk();
    expect($second->fresh()->starts_at->equalTo($first->fresh()->starts_at))->toBeTrue()
        ->and(Appointment::count())->toBe(2);
})->with([
    'numbered street' => ['12 rue Test', null],
    'named hamlet' => ['LIEU DIT LES CHARMES, 75012 Paris', 'LD Les Charmes'],
    'named commercial zone' => ['ZONE D ACTIVITES DE LA PALE', 'Zone d’activités de la Pale'],
    'named quay' => ['QUAI BRAMARD', null],
]);

it('offers to place an unbooked neighbor when replacing its paired appointment', function (bool $viaCalendar) {
    ($this->place)()->assertCreated()->assertJsonPath('linked_lot_offer.move', false);
    $first = $this->first->fresh()->appointment;
    $operation = $first->dossierOperation;
    $slot = [...$this->slot, 'starts_at' => '2026-12-08T11:00:00+01:00'];
    if ($viaCalendar) {
        $request = ['crm_appointment_id' => 'rebook-'.$operation->id];
        $context = $this->postJson(route('planner.book.analyze'), $request)->assertOk()->json('crm_appointment.reschedule_context');
        $response = $this->postJson(route('planner.book.appointments.store'), $slot + $request + ['reschedule_context' => $context]);
    } else {
        $response = $this->patchJson(route('v2.dossiers.appointments.reschedule', [$operation->dossier, $operation]), $slot + [
            'appointment_id' => $first->id, 'version' => $operation->dossier->version, 'updated_at' => $first->updated_at->toIso8601String(),
        ]);
    }
    $next = $response->assertOk()->assertJsonPath('linked_lot_offer.move', false)->assertJsonPath('linked_lot_offer.additional', true)
        ->json('linked_lot_offer');

    expect($this->second->fresh()->appointment_id)->toBeNull();
    ($this->confirmPair)($next['token'])->assertOk();
    expect($this->second->fresh()->appointment->starts_at->equalTo($first->fresh()->starts_at))->toBeTrue();
})->with(['quick replacement' => [false], 'calendar replacement' => [true]]);

it('offers to move the scheduled twin when a withdrawn appointment receives a new reservation', function (bool $viaCalendar) {
    ($this->confirmPair)(($this->place)()->assertCreated()->json('linked_lot_offer.token'))->assertOk();
    $previous = $this->first->fresh()->appointment;
    $neighbor = $this->second->fresh()->appointment;
    $operation = $previous->dossierOperation;
    $this->patch(route('v2.dossiers.operations.status', [$operation->dossier, $operation]), [
        'version' => $operation->dossier->version, 'status' => 'problem',
    ])->assertRedirect();
    expect($this->first->fresh()->appointment_id)->toBeNull();

    $slot = [...$this->slot, 'starts_at' => '2026-12-08T11:00:00+01:00'];
    if ($viaCalendar) {
        $request = ['crm_appointment_id' => 'rebook-'.$operation->id];
        $context = $this->postJson(route('planner.book.analyze'), $request)->assertOk()->json('crm_appointment.reschedule_context');
        $response = $this->postJson(route('planner.book.appointments.store'), $slot + $request + ['reschedule_context' => $context]);
    } else {
        $response = $this->patchJson(route('v2.dossiers.appointments.reschedule', [$operation->dossier, $operation]), $slot + [
            'appointment_id' => null, 'version' => $operation->dossier->fresh()->version, 'updated_at' => null,
        ]);
    }
    $offer = $response->assertOk()->assertJsonPath('linked_lot_offer.move', true)->json('linked_lot_offer');
    expect($neighbor->fresh()->starts_at->equalTo($neighbor->starts_at))->toBeTrue();
    ($this->confirmPair)($offer['token'])->assertOk()->assertJsonPath('appointment_id', $neighbor->id);

    $replacement = $this->first->fresh()->appointment;
    expect($replacement->id)->not->toBe($previous->id)
        ->and($neighbor->fresh()->starts_at->equalTo($replacement->starts_at))->toBeTrue()
        ->and(Appointment::query()->onPlanning()->count())->toBe(2);
})->with(['quick replacement' => [false], 'calendar replacement' => [true]]);

it('offers a neighboring problem appointment even after its old slot was withdrawn or passed', function (bool $withdrawn, bool $viaCalendar) {
    $initial = ($this->place)()->assertCreated()->json('linked_lot_offer.token');
    ($this->confirmPair)($initial)->assertOk();
    $first = $this->first->fresh()->appointment;
    $second = $this->second->fresh()->appointment;
    $second->update(['duration_minutes' => 40, 'ends_at' => $second->starts_at->copy()->addMinutes(40)]);
    if (! $withdrawn) {
        $this->travelTo($first->starts_at->copy()->addHours(2));
    }

    foreach ([$first, $second] as $previous) {
        $operation = $previous->dossierOperation;
        if ($withdrawn) {
            $this->patch(route('v2.dossiers.operations.status', [$operation->dossier, $operation]), [
                'version' => $operation->dossier->version, 'status' => 'problem',
            ])->assertRedirect();
        } else {
            app(DossierWorkflow::class)->reportProblem($this->actor, $operation->dossier, $operation, [
                'version' => $operation->dossier->version, 'appointment_id' => $previous->id, 'comment' => 'Absent (test).',
            ]);
        }
    }

    $operation = $first->dossierOperation->fresh();
    $startsAt = '2026-12-08T11:00:00+01:00';
    $slot = [...$this->slot, 'starts_at' => $startsAt];
    if ($viaCalendar) {
        $request = ['crm_appointment_id' => 'rebook-'.$operation->id];
        $context = $this->postJson(route('planner.book.analyze'), $request)->assertOk()->json('crm_appointment.reschedule_context');
        $response = $this->postJson(route('planner.book.appointments.store'), $slot + $request + ['reschedule_context' => $context]);
    } else {
        $old = $first->fresh();
        $response = $this->patchJson(route('v2.dossiers.appointments.reschedule', [$operation->dossier, $operation]), $slot + [
            'appointment_id' => $withdrawn ? null : $old->id,
            'version' => $operation->dossier->version, 'updated_at' => $withdrawn ? null : $old->updated_at->toIso8601String(),
        ]);
    }

    $offer = $response->assertSuccessful()->assertJsonPath('linked_lot_offer.rebook_problem', true)
        ->assertJsonPath('linked_lot_offer.additional', false)->assertJsonPath('linked_lot_offer.move', ! $withdrawn)->json('linked_lot_offer');
    expect(Appointment::onPlanning()->count())->toBe(1)
        ->and($this->second->fresh()->appointment_id)->toBe($withdrawn ? null : $second->id);
    ($this->confirmPair)($offer['token'])->assertOk();
    ($this->confirmPair)($offer['token'])->assertUnprocessable();

    $anchor = $this->first->fresh()->appointment;
    $neighbor = $this->second->fresh()->appointment;
    expect($neighbor->starts_at->equalTo($anchor->starts_at))->toBeTrue()
        ->and($neighbor->technician_id)->toBe($anchor->technician_id)
        ->and($neighbor->duration_minutes)->toBe(40)
        ->and($neighbor->dossierOperation->legacy_status)->toBe('RDV ATTENTE VISITE')
        ->and(Appointment::onPlanning()->count())->toBe(2)
        ->and(Appointment::withTrashed()->count())->toBe($withdrawn ? 4 : 2);
})->with([
    'quick replacement after withdrawal' => [true, false],
    'calendar replacement after withdrawal' => [true, true],
    'quick replacement of a past problem' => [false, false],
    'calendar replacement of a past problem' => [false, true],
]);

it('does not replan a neighboring problem if its status changes after the offer', function () {
    $neighbor = app(LotDossiers::class)->prepare($this->second);
    $neighbor->forceFill(['legacy_status' => 'PROBLÈME RENDEZ-VOUS'])->save();
    $token = ($this->place)()->assertCreated()->assertJsonPath('linked_lot_offer.rebook_problem', true)
        ->json('linked_lot_offer.token');
    $neighbor->forceFill(['legacy_status' => 'RAPPORT GENIUS'])->save();

    ($this->confirmPair)($token)->assertUnprocessable();
    expect(Appointment::count())->toBe(1)->and($this->second->fresh()->appointment_id)->toBeNull();
});

it('does not group two rows that share only a town or an approximate position', function (string $firstAddress, string $secondAddress) {
    $this->first->address = $firstAddress;
    $this->second->address = $secondAddress;
    foreach ([$this->first, $this->second] as $row) {
        $row->update(['raw_payload' => ['location_review' => LotImportLocation::review('city', $row->getAttributes(), $this->actor->id)]]);
    }
    ($this->place)()->assertCreated()->assertJsonPath('linked_lot_offer', null);
})->with([
    'town only' => ['75012 Paris', '75012 Paris'],
    'different streets' => ['12 rue Test', '14 rue Test'],
    'unnamed hamlet' => ['Lieu-dit', 'Lieu-dit'],
    'unnamed commercial zone' => ['Zone d’activités', 'Zone d’activités'],
    'quay named only after the town' => ['Quai de Paris', 'Quai de Paris'],
    'different named zones' => ['Zone d’activités de la Pale', 'Zone d’activités des Saules'],
    'different hamlets' => ['Lieu-dit Les Charmes', 'Lieu-dit Les Saules'],
]);

it('still rejects overlap with a third visit at a different location after offering a pair', function () {
    $token = ($this->place)()->assertCreated()->json('linked_lot_offer.token');
    $first = $this->first->fresh()->appointment;
    Appointment::forceCreate([
        ...$first->only(['technician_id', 'service_id', 'created_by', 'customer_first_name', 'customer_last_name', 'customer_phone',
            'starts_at', 'ends_at', 'duration_minutes', 'status']),
        'address' => '150 avenue différente, 75020 Paris', 'latitude' => 48.88, 'longitude' => 2.45,
    ]);

    ($this->confirmPair)($token)->assertUnprocessable()->assertJsonValidationErrors('starts_at');
    expect($this->second->fresh()->appointment_id)->toBeNull();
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
