<?php

use App\Models\Appointment;
use App\Models\Department;
use App\Models\Dossier;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\Service;
use App\Models\User;
use App\Services\BookingPendingCounts;
use App\Services\CoffracAppointmentService;
use App\Services\Crm\LotDossiers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

it('finds older booking lots beyond the former 50-lot cap', function () {
    config(['crm.v2_enabled' => true]);
    $actor = User::factory()->create(['role' => 0]);
    foreach (range(0, 55) as $index) {
        $lot = Lot::create(['name' => $index === 0 ? 'PICOTY 7' : 'Lot récent '.$index,
            'type' => Lot::TYPE_FULL_CONTROL, 'created_by' => $actor->id]);
        $lot->appointments()->create(['customer_name' => 'Dossier test', 'status' => LotAppointment::STATUS_PENDING]);
    }
    $this->actingAs($actor)->get(route('planner.book', ['lot_q' => 'PICOTY 7']))->assertOk()
        ->assertViewHas('lotRequests', fn ($lots) => $lots->total() === 1 && $lots->first()['title'] === 'PICOTY 7');
    $this->get(route('planner.book', ['lot_page' => 3]))->assertOk()
        ->assertViewHas('lotRequests', fn ($lots) => $lots->last()['title'] === 'PICOTY 7');
});

it('filters the flat lot view by the CRM status and flags problems on the lot card', function () {
    config(['crm.v2_enabled' => true]);
    $actor = User::factory()->create(['role' => 0]);
    $service = Service::create(['name' => 'Fiche fictive', 'type' => 'COFFRAC', 'average_duration_minutes' => 60]);
    $lot = Lot::create(['name' => 'Lot avec problème', 'type' => Lot::TYPE_FULL_CONTROL, 'created_by' => $actor->id, 'service_id' => $service->id]);
    $row = $lot->appointments()->create(['customer_name' => 'Dossier à rappeler', 'status' => LotAppointment::STATUS_PENDING]);
    $operation = app(LotDossiers::class)->ensure($row);
    $operation->forceFill(['legacy_status' => 'PROBLÈME RENDEZ-VOUS'])->save();
    $this->actingAs($actor)->get(route('manager.lots'))->assertOk()->assertSee('1 problème(s) RDV');
    $this->get(route('manager.lots', ['view' => 'dossiers', 'dossier_status' => 'problem']))->assertOk()
        ->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && $rows->first()->id === $row->id)
        ->assertSee('bg-orange-200', false);
    $this->get(route('planner.book.lots.appointments.dossier', $row))->assertRedirect(route('v2.dossiers.show', $operation->dossier_id));
});

it('explains hidden archived lots and uses the saved objective for both the number and the bar', function () {
    config(['crm.v2_enabled' => true]);
    $actor = User::factory()->create(['role' => 0]);
    $lot = Lot::create(['name' => 'Lot objectif test', 'type' => Lot::TYPE_FULL_CONTROL, 'created_by' => $actor->id, 'status' => Lot::STATUS_IN_PROGRESS]);
    $lot->appointments()->create(['customer_name' => 'RDV traité test', 'status' => LotAppointment::STATUS_PLACED]);
    $lot->appointments()->create(['customer_name' => 'RDV restant test', 'status' => LotAppointment::STATUS_PENDING]);
    $page = route('planner.book', ['lot_q' => $lot->name]);
    $this->actingAs($actor)->from($page)->patch(route('manager.lots.appointment-targets.update', $lot), ['physical_appointment_target_count' => 4])
        ->assertRedirect($page);
    $this->get($page)->assertOk()->assertSee('1 / 4 objectif')->assertSee('width:25%;background:var(--gc-primary)', false)->assertSee('>25%</span>', false);
    $lot->update(['status' => Lot::STATUS_ARCHIVED]);
    $this->get($page)->assertOk()->assertSee('Lot archivé');
});

it('allows planning notes before placement without granting general lot updates or creating a dossier', function () {
    config(['crm.v2_enabled' => true]);
    $planner = User::factory()->create(['role' => 1, 'admin' => false]);
    $lot = Lot::create(['name' => 'Lot échantillonné', 'type' => Lot::TYPE_SAMPLE_CONTROL, 'created_by' => $planner->id, 'sampling_percentage' => 20]);
    $row = $lot->appointments()->create(['customer_name' => 'Dossier avant placement', 'status' => LotAppointment::STATUS_PENDING]);
    $this->actingAs($planner)->get(route('planner.book.lots.appointments.dossier', $row))->assertOk()->assertSee('data-notes-only', false);
    $url = route('planner.book.lots.appointments.notes', $row);
    $version = $this->getJson($url)->assertOk()->json('row_version');
    $this->postJson($url, ['row_version' => $version, 'comment' => 'Note interne test.', 'status' => 'cancelled'])
        ->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->postJson($url, ['row_version' => $version, 'comment' => 'Note interne test.'])->assertOk()
        ->assertJsonPath('activities.0.body', 'Note interne test.');
    expect(Dossier::count())->toBe(0);
    $this->patchJson(route('manager.lots.update', $lot), [])->assertForbidden();
});

it('prepares just the selected sample row and plans either from its CRM fiche or directly from the lot', function (bool $openFiche) {
    config(['crm.v2_enabled' => true, 'services.mapbox.token' => null]);
    Http::fake();
    Queue::fake();
    Mail::fake();
    $planner = User::factory()->create(['role' => 1, 'admin' => false]);
    $service = Service::create(['name' => 'Contrôle test', 'type' => 'COFFRAC', 'average_duration_minutes' => 60]);
    $lot = Lot::create(['name' => 'Échantillon test', 'type' => Lot::TYPE_SAMPLE_CONTROL, 'service_id' => $service->id,
        'created_by' => $planner->id, 'sampling_percentage' => 50]);
    $row = $lot->appointments()->create(['customer_name' => 'Nom fictif', 'address' => '12 rue Test', 'postal_code' => '75012',
        'city' => 'Paris', 'department_code' => '75', 'latitude' => 48.84, 'longitude' => 2.39, 'status' => LotAppointment::STATUS_PENDING]);
    $other = $lot->appointments()->create(['customer_name' => 'Autre ligne', 'status' => LotAppointment::STATUS_PENDING]);
    $url = route('planner.book.lots.appointments.dossier', $row);
    $prepare = route('planner.book.lots.appointments.dossier.prepare', $row);
    $this->actingAs($planner)->get($url)->assertOk()->assertSee('Créer et ouvrir la fiche CRM');
    expect(Dossier::count())->toBe(0);
    if ($openFiche) {
        $this->post($prepare)->assertRedirect();
        $operation = $row->fresh()->crmOperation;
        $dossierUrl = route('v2.dossiers.show', $operation->dossier_id);
        $this->post($prepare)->assertRedirect($dossierUrl);
        expect(Dossier::count())->toBe(1)->and(Appointment::count())->toBe(0);
        Queue::assertNothingPushed();
        Mail::assertNothingOutgoing();
        $book = route('planner.book', ['lot_appointment_id' => $row->id]);
        $this->get($dossierUrl)->assertOk()->assertSee('href="'.$book.'" target="_top"', false);
        $this->get($book)->assertOk()->assertViewHas('initialLotAppointmentId', $row->id);
        $this->getJson(route('planner.book.crm-appointments.index'))->assertJsonCount(0, 'appointments');
    } else {
        $this->get(route('planner.book', ['lot_q' => $lot->name]))->assertOk()->assertSee('Placer le RDV');
    }

    Department::updateOrCreate(['code' => '75'], ['name' => 'Paris']);
    $technician = User::factory()->create(['role' => 2, 'admin' => false, 'latitude' => 48.85, 'longitude' => 2.39,
        'day_start_time' => '08:00', 'day_end_time' => '18:00', 'notification_mail_enabled' => false, 'notification_push_enabled' => false]);
    $technician->services()->attach($service);
    $technician->departments()->attach('75');
    $this->postJson(route('planner.book.analyze'), ['lot_appointment_id' => $row->id])
        ->assertOk()->assertJsonPath('crm_appointment.lot_appointment_id', $row->id);
    $this->postJson(route('planner.book.appointments.store'), [
        'lot_appointment_id' => $row->id, 'technician_id' => $technician->id, 'duration_minutes' => 60,
        'starts_at' => now()->addWeekdays(2)->setTime(10, 0)->format('Y-m-d\TH:i:s'),
    ])->assertCreated()->assertJsonPath('global_plus.id', $row->id);
    $row->refresh();
    expect(Dossier::count())->toBe(1)
        ->and($row->fresh()->appointment_id)->toBe(Appointment::sole()->id)
        ->and($row->crmOperation->legacy_status)->toBe('RDV ATTENTE VISITE')
        ->and($other->fresh()->dossier_operation_id)->toBeNull();
    Http::assertNothingSent();
})->with([true, false]);

it('refuses to materialize an excluded sample row or allow a technician to prepare a fiche', function () {
    config(['crm.v2_enabled' => true]);
    $actor = User::factory()->create(['role' => 1, 'admin' => false]);
    $service = Service::create(['name' => 'Test', 'type' => 'COFFRAC', 'average_duration_minutes' => 60]);
    $lot = Lot::create(['name' => 'Lot test', 'type' => Lot::TYPE_SAMPLE_CONTROL, 'service_id' => $service->id, 'created_by' => $actor->id]);
    $row = $lot->appointments()->create(['customer_name' => 'Nom fictif', 'excluded_from_lot_stats' => true, 'status' => LotAppointment::STATUS_PENDING]);
    $url = route('planner.book.lots.appointments.dossier.prepare', $row);
    $this->actingAs($actor)->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('lot_appointment_id');
    $this->actingAs(User::factory()->create(['role' => 2]))->postJson($url)->assertForbidden();
    expect(Dossier::count())->toBe(0);
});

it('removes completed lots from the queue without archiving them and restores them after an approved objective increase', function (string $type) {
    config(['crm.v2_enabled' => true]);
    $actor = User::factory()->create(['role' => 0, 'admin' => false]);
    $lot = Lot::create([
        'name' => 'Lot objectif atteint', 'type' => $type, 'created_by' => $actor->id, 'sampling_percentage' => 30,
        'physical_sampling_percentage' => 30, 'contact_sampling_percentage' => 30,
    ]);
    $remaining = $lot->appointments()->create(['customer_name' => 'Ligne encore disponible', 'status' => LotAppointment::STATUS_PENDING]);
    if ($lot->supportsPhysicalProcessing()) {
        $lot->appointments()->create(['customer_name' => 'Déjà placé', 'status' => LotAppointment::STATUS_PLACED]);
    }
    if ($lot->supportsContactProcessing()) {
        $lot->appointments()->create(['customer_name' => 'Déjà contacté', 'status' => LotAppointment::STATUS_CONTACT_PROCESSED]);
    }

    $book = route('planner.book', ['lot_q' => $lot->name]);
    $lotPage = route('manager.lots.show', $lot);
    $this->actingAs($actor)->get($book)->assertOk()
        ->assertViewHas('lotRequests', fn ($list) => $list->total() === 0)
        ->assertSee('Objectif de placement ou de contact atteint')->assertSee($lotPage, false);
    $this->get($lotPage)->assertOk()->assertSee('Ligne encore disponible');
    expect($lot->fresh()->status)->toBe(Lot::STATUS_IN_PROGRESS);

    if ($lot->supportsContactProcessing()) {
        $this->postJson(route('planner.book.lots.appointments.contact', $remaining), [
            'contact_satisfaction' => true, 'contact_comment' => 'Contact test',
        ])->assertUnprocessable();
    }
    $this->from($lotPage)->patch(route('manager.lots.appointment-targets.update', $lot), [
        'physical_appointment_target_count' => $lot->supportsPhysicalProcessing() ? 2 : null,
        'contact_appointment_target_count' => $lot->supportsContactProcessing() ? 2 : null,
    ])->assertRedirect($lotPage);
    $this->get($book)->assertOk()->assertViewHas('lotRequests', fn ($list) => $list->total() === 1)
        ->assertSee('data-lot-appointment-row="'.$remaining->id.'"', false);
})->with([Lot::TYPE_SAMPLE_CONTROL, Lot::TYPE_SAMPLE_CONTACT_CONTROL, Lot::TYPE_HYBRID_LOCATION_CONTACT]);

it('excludes a problem row from the fast queue and keeps it available for explicit replanning and filtering in the lot', function () {
    config(['crm.v2_enabled' => true, 'services.mapbox.token' => null]);
    Http::fake();
    $actor = User::factory()->create(['role' => 0, 'admin' => false]);
    $service = Service::create(['name' => 'Fiche fictive', 'type' => 'COFFRAC', 'average_duration_minutes' => 60]);
    $lot = Lot::create(['name' => 'Lot problème', 'type' => Lot::TYPE_FULL_CONTROL, 'service_id' => $service->id, 'created_by' => $actor->id]);
    $problem = $lot->appointments()->create(['customer_name' => 'Ligne à rappeler', 'address' => '12 rue Test', 'postal_code' => '75012',
        'city' => 'Paris', 'department_code' => '75', 'latitude' => 48.84, 'longitude' => 2.39, 'status' => LotAppointment::STATUS_PENDING]);
    $other = $lot->appointments()->create(['customer_name' => 'Ligne dans la file', 'status' => LotAppointment::STATUS_PENDING]);
    $operation = app(LotDossiers::class)->ensure($problem);
    $dossier = $operation->dossier;
    $this->actingAs($actor)->post(route('v2.dossiers.operations.problem', [$dossier, $operation]), [
        'version' => $dossier->version, 'comment' => 'Bénéficiaire indisponible.',
        'problem_type' => collect(app(CoffracAppointmentService::class)->problemTypes(allowRemote: false))->firstWhere('requires_recall', false)['value'],
    ])->assertSessionHas('booking_queue_changed', true)->assertRedirect();
    expect(app(BookingPendingCounts::class)->snapshot()['sources']['lots'])->toBe(1);
    $this->get(route('planner.book', ['lot_q' => $lot->name]))->assertOk()
        ->assertDontSee('data-lot-appointment-row="'.$problem->id.'"', false)
        ->assertSee('data-lot-appointment-row="'.$other->id.'"', false);
    $this->postJson(route('planner.book.analyze'), ['lot_appointment_id' => $problem->id])->assertNotFound();
    $this->get(route('manager.lots.show', ['lot' => $lot, 'appointment_dossier_status' => 'problem']))->assertOk()
        ->assertViewHas('appointments', fn ($page) => $page->total() === 1 && $page->first()['id'] === $problem->id)
        ->assertSee('bg-orange-200', false);
    $this->get(route('manager.lots', ['q' => $lot->name]))->assertOk()
        ->assertViewHas('lots', fn ($list) => $list->first()['appointments_count'] === 2);
    $this->get(route('v2.dossiers.show', $dossier))->assertOk()
        ->assertSee(route('planner.book', ['crm_appointment_id' => 'rebook-'.$operation->id]), false)
        ->assertDontSee('data-operation-booking', false);
    $this->postJson(route('planner.book.analyze'), ['crm_appointment_id' => 'rebook-'.$operation->id])
        ->assertOk()->assertJsonPath('crm_appointment.is_replacement', true);
    expect($problem->fresh()->status)->toBe(LotAppointment::STATUS_PENDING);
    Http::assertNothingSent();
});
