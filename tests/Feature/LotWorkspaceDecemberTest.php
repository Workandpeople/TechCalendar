<?php

use App\Models\Dossier;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\Service;
use App\Models\User;
use App\Services\Crm\LotDossiers;
use Illuminate\Foundation\Testing\RefreshDatabase;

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
        ->assertSee('bg-orange-100', false);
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
