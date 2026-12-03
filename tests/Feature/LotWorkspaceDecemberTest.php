<?php

use App\Models\Appointment;
use App\Models\Department;
use App\Models\Dossier;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\MobileAccessToken;
use App\Models\Service;
use App\Models\User;
use App\Services\BookingPendingCounts;
use App\Services\CoffracAppointmentService;
use App\Services\Crm\LotDossiers;
use App\Services\Mymar\MymarCalendarFeed;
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

it('places just the selected sample row once and sends it to the assigned technician planning', function (string $path) {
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
    if ($path !== 'direct') {
        $this->post($prepare)->assertRedirect();
        $operation = $row->fresh()->crmOperation;
        $dossierUrl = route('v2.dossiers.show', $operation->dossier_id);
        $this->post($prepare)->assertRedirect($dossierUrl);
        expect(Dossier::count())->toBe(1)->and(Appointment::count())->toBe(0);
        Queue::assertNothingPushed();
        Mail::assertNothingOutgoing();
        $book = route('planner.book', ['lot_appointment_id' => $row->id]);
        $quickUrl = route('v2.dossiers.appointments.reschedule', [$operation->dossier, $operation], false);
        $this->get($dossierUrl)->assertOk()
            ->assertSee('Replacer rapidement')->assertSee('Replanifier avec le planning')
            ->assertSee('data-quick-reschedule-url="'.$quickUrl.'"', false)
            ->assertSee('href="'.$book.'" target="_top"', false);
        $draft = $this->getJson($quickUrl)->assertOk()->assertJsonPath('appointment_id', null)->json();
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
    $start = now()->addWeekdays(2)->setTime(10, 0);
    $slot = ['technician_id' => $technician->id, 'duration_minutes' => 60, 'starts_at' => $start->format('Y-m-d\TH:i:s')];
    if ($path !== 'direct') {
        $quickPayload = $slot + ['version' => $draft['version'], 'appointment_id' => null, 'updated_at' => null];
    }
    if ($path === 'quick') {
        $this->patchJson($quickUrl, $quickPayload)->assertOk()->assertJsonPath('created', true);
    } else {
        $this->postJson(route('planner.book.analyze'), ['lot_appointment_id' => $row->id])
            ->assertOk()->assertJsonPath('crm_appointment.lot_appointment_id', $row->id);
        $this->postJson(route('planner.book.appointments.store'), $slot + ['lot_appointment_id' => $row->id])
            ->assertCreated()->assertJsonPath('global_plus.id', $row->id);
    }
    $row->refresh();
    $visit = Appointment::sole();
    $operation = $row->crmOperation;
    expect(Dossier::count())->toBe(1)
        ->and($row->appointment_id)->toBe($visit->id)
        ->and($visit->dossier_operation_id)->toBe($operation->id)
        ->and($row->status)->toBe(LotAppointment::STATUS_PLACED)
        ->and($operation->legacy_status)->toBe('RDV ATTENTE VISITE')
        ->and($visit->technician_id)->toBe($technician->id)
        ->and($other->fresh()->dossier_operation_id)->toBeNull();
    $this->postJson(route('planner.book.appointments.store'), $slot + ['lot_appointment_id' => $row->id])->assertNotFound();
    if ($path !== 'direct') {
        $this->patchJson($quickUrl, $quickPayload)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->get($dossierUrl)->assertOk()->assertSee('href="'.route('planner.book', ['crm_appointment_id' => 'rebook-'.$operation->id]).'" target="_top"', false);
        $rebook = $this->postJson(route('planner.book.analyze'), ['crm_appointment_id' => 'rebook-'.$operation->id])
            ->assertOk()->assertJsonPath('crm_appointment.replace_appointment_id', $visit->id)->json('crm_appointment');
        $nextSlot = [...$slot, 'starts_at' => $start->copy()->addHour()->format('Y-m-d\TH:i:s')];
        $this->postJson(route('planner.book.appointments.store'), $nextSlot + [
            'crm_appointment_id' => $rebook['id'], 'reschedule_context' => $rebook['reschedule_context'],
        ])->assertOk()->assertJsonPath('appointment_id', $visit->id);
        $visit->refresh();
        expect($row->fresh()->appointment_id)->toBe($visit->id);
    }
    expect(Appointment::withTrashed()->count())->toBe(1);
    $window = ['start' => $start->copy()->startOfDay()->toIso8601String(), 'end' => $start->copy()->addDay()->startOfDay()->toIso8601String()];
    $this->actingAs($technician)->postJson(route('tech.planning.events'), $window)->assertOk()
        ->assertJsonCount(1, 'events')->assertJsonPath('events.0.id', $visit->id)
        ->assertJsonPath('events.0.start', $visit->starts_at->toIso8601String());
    $otherTechnician = User::factory()->create(['role' => 2, 'admin' => false]);
    $this->actingAs($otherTechnician)->postJson(route('tech.planning.events'), $window)
        ->assertOk()->assertJsonCount(0, 'events');
    $this->mock(MymarCalendarFeed::class)->shouldReceive('window')->withAnyArgs()->andReturn(['events' => [], 'state' => 'disabled']);
    $mobileUrl = route('api.mobile.planning', ['start' => $start->toDateString(), 'end' => $start->toDateString()]);
    foreach ([$technician, $otherTechnician] as $account) {
        $token = bin2hex(random_bytes(32));
        MobileAccessToken::create(['user_id' => $account->id, 'token_hash' => hash('sha256', $token)]);
        $response = $this->getJson($mobileUrl, ['Authorization' => 'Bearer '.$token])->assertOk()
            ->assertJsonCount($account->is($technician) ? 1 : 0, 'appointments');
        if ($account->is($technician)) {
            $response->assertJsonPath('appointments.0.id', $visit->id)
                ->assertJsonPath('appointments.0.starts_at', $visit->starts_at->toIso8601String());
        }
    }
    Http::assertNothingSent();
})->with(['quick', 'calendar', 'direct']);

it('rejects a stale quick form after a sample lot reaches its objective or the row changes fiche', function (bool $reassigned) {
    config(['crm.v2_enabled' => true, 'services.mapbox.token' => null]);
    Http::fake();
    $actor = User::factory()->create(['role' => 1, 'admin' => false]);
    $service = Service::create(['name' => 'Fiche fictive', 'type' => 'COFFRAC', 'average_duration_minutes' => 60]);
    $tech = User::factory()->create(['role' => 2, 'admin' => false, 'day_start_time' => '08:00', 'day_end_time' => '18:00']);
    $tech->services()->attach($service);
    $lot = Lot::create(['name' => 'Échantillon test', 'type' => Lot::TYPE_SAMPLE_CONTROL, 'service_id' => $service->id,
        'created_by' => $actor->id, 'sampling_percentage' => 100]);
    $row = $lot->appointments()->create(['customer_name' => 'Bénéficiaire fictif', 'address' => '12 rue Test', 'postal_code' => '75012',
        'city' => 'Paris', 'department_code' => '75', 'latitude' => 48.84, 'longitude' => 2.39, 'status' => LotAppointment::STATUS_PENDING]);
    $this->actingAs($actor)->post(route('planner.book.lots.appointments.dossier.prepare', $row))->assertRedirect();
    $operation = $row->fresh()->crmOperation;
    $quickUrl = route('v2.dossiers.appointments.reschedule', [$operation->dossier, $operation]);
    $draft = $this->getJson($quickUrl)->assertOk()->json();
    $otherOperation = null;
    if ($reassigned) {
        $otherOperation = Dossier::create(['reference' => 'FICTIF-RATTACHEMENT', 'address' => '12 rue Test', 'city' => 'Paris'])
            ->operations()->create(['service_id' => $service->id]);
        $row->forceFill(['dossier_operation_id' => $otherOperation->id])->save();
    } else {
        $lot->update(['physical_appointment_target_count' => 0]);
    }
    $payload = [
        'version' => $draft['version'], 'appointment_id' => null, 'updated_at' => null, 'technician_id' => $tech->id,
        'starts_at' => now()->addWeekdays(2)->setTime(10, 0)->format('Y-m-d\TH:i:s'), 'duration_minutes' => 60,
    ];
    $response = $this->patchJson($quickUrl, $payload)->assertUnprocessable();
    if ($reassigned) {
        $response->assertJsonValidationErrors('lot_appointment_id');
    } else {
        $response->assertJsonPath('conflicts.0.type', 'lot_target')->assertJsonPath('can_force', true);
    }
    expect(Appointment::count())->toBe(0)->and($row->fresh()->appointment_id)->toBeNull()
        ->and($row->fresh()->dossier_operation_id)->toBe($otherOperation?->id ?? $operation->id);
    if (! $reassigned) {
        $this->patchJson($quickUrl, $payload + ['force_placement' => true, 'force_confirmed' => true])->assertOk()->assertJsonPath('created', true);
        expect($row->fresh()->appointment_id)->toBe(Appointment::sole()->id);
    }
})->with([false, true]);

it('prepares a CRM fiche from an active lot objective already reached and previews notes privately', function () {
    config(['crm.v2_enabled' => true]);
    $actor = User::factory()->create(['role' => 0, 'admin' => false]);
    $service = Service::create(['name' => 'Fiche fictive', 'type' => 'COFFRAC', 'average_duration_minutes' => 60]);
    $lot = Lot::create(['name' => 'Lot objectif atteint', 'type' => Lot::TYPE_SAMPLE_CONTROL, 'service_id' => $service->id,
        'created_by' => $actor->id, 'physical_appointment_target_count' => 1]);
    $lot->appointments()->create(['customer_name' => 'Déjà placé', 'status' => LotAppointment::STATUS_PLACED]);
    $row = $lot->appointments()->create(['customer_name' => 'Client voisin', 'status' => LotAppointment::STATUS_PENDING]);
    $row->activities()->create(['author_id' => $actor->id, 'body' => '<p>Rappel du client</p>', 'recall_at' => now()->addDay()]);
    $apercu = route('planner.book.lots.appointments.follow-up-preview', $row);
    $suivi = route('manager.lots.appointments.follow-up', $row);
    $this->actingAs($actor)->getJson($suivi)->assertOk()
        ->assertJsonPath('prepare_url', route('planner.book.lots.appointments.dossier.prepare', $row));
    $this->getJson($apercu)->assertOk()->assertJsonPath('items.0.text', 'Rappel du client')->assertDontSee('<p>');
    $this->postJson(route('planner.book.lots.appointments.dossier.prepare', $row))->assertOk();
    $operation = $row->fresh()->crmOperation;
    $this->getJson($suivi)->assertOk()->assertJsonPath('prepare_url', null)
        ->assertJsonPath('reschedule_url', route('v2.dossiers.appointments.reschedule', [$operation->dossier, $operation]));
    $this->getJson($apercu)->assertOk()->assertJsonCount(1, 'items');
    $this->actingAs(User::factory()->create(['role' => 2]))->getJson($apercu)->assertForbidden();
    expect(Appointment::count())->toBe(0);
});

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

it('shows a problem row beside a placeable row without allowing fast placement or counting it', function () {
    config(['crm.v2_enabled' => true, 'services.mapbox.token' => null]);
    Http::fake();
    $actor = User::factory()->create(['role' => 0, 'admin' => false]);
    $service = Service::create(['name' => 'Fiche fictive', 'type' => 'COFFRAC', 'average_duration_minutes' => 60]);
    $lot = Lot::create(['name' => 'Lot problème', 'type' => Lot::TYPE_FULL_CONTROL, 'service_id' => $service->id, 'created_by' => $actor->id]);
    $problem = $lot->appointments()->create(['customer_name' => 'Ligne à rappeler', 'address' => '12 rue Test', 'postal_code' => '75012',
        'city' => 'Paris', 'department_code' => '75', 'latitude' => 48.84, 'longitude' => 2.39, 'status' => LotAppointment::STATUS_PENDING]);
    $other = $lot->appointments()->create(['customer_name' => 'Ligne dans la file', 'address' => '18 rue Test', 'postal_code' => '75012',
        'city' => 'Paris', 'department_code' => '75', 'latitude' => 48.84, 'longitude' => 2.39, 'status' => LotAppointment::STATUS_PENDING]);
    $operation = app(LotDossiers::class)->ensure($problem);
    $dossier = $operation->dossier;
    $this->actingAs($actor)->post(route('v2.dossiers.operations.problem', [$dossier, $operation]), [
        'version' => $dossier->version, 'comment' => 'Bénéficiaire indisponible.',
        'problem_type' => collect(app(CoffracAppointmentService::class)->problemTypes(allowRemote: false))->firstWhere('requires_recall', false)['value'],
    ])->assertSessionHas('booking_queue_changed', true)->assertRedirect();
    expect(app(BookingPendingCounts::class)->snapshot()['sources']['lots'])->toBe(1);
    $booking = $this->get(route('planner.book', ['lot_q' => $lot->name]))->assertOk()
        ->assertSee('1 en problème RDV')
        ->assertSee('data-lot-appointment-row="'.$problem->id.'"', false)
        ->assertSee('data-lot-appointment-row="'.$other->id.'"', false);
    $bookingLot = $booking->viewData('lotRequests')->first();
    expect($bookingLot['placeable_count'])->toBe(1)
        ->and($bookingLot['appointments']->firstWhere('id', $problem->id)['can_search'])->toBeFalse()
        ->and($bookingLot['appointments']->firstWhere('id', $problem->id)['can_contact'])->toBeFalse()
        ->and($bookingLot['appointments']->firstWhere('id', $other->id)['can_search'])->toBeTrue();
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8" ?>'.$booking->getContent(), LIBXML_NONET);
    $xpath = new DOMXPath($document);
    $problemRow = $xpath->query('//*[@data-lot-appointment-row="'.$problem->id.'" and @data-lot-filter-status="problem"]')->item(0);
    expect($problemRow)->not->toBeNull()
        ->and($xpath->query('.//a[@data-booking-dossier-link]', $problemRow)->length)->toBe(1)
        ->and($xpath->query('.//button[contains(@class, "lot-appointment-book-button")]', $problemRow)->length)->toBe(0);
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
