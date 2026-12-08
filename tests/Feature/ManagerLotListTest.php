<?php

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true, 'app.timezone' => 'Europe/Paris']);
    $this->actor = User::factory()->create(['role' => 0]);
    $this->service = Service::create(['name' => 'Prestation test', 'type' => 'COFFRAC', 'average_duration_minutes' => 60]);
    $this->lot = Lot::create(['name' => 'Lot principal', 'type' => Lot::TYPE_FULL_CONTROL,
        'created_by' => $this->actor->id, 'service_id' => $this->service->id]);
    $this->actingAs($this->actor);
});

it('shows one row per lot and counts the entire lot by current CRM or lot status', function () {
    $other = Lot::create(['name' => 'Lot secondaire', 'type' => Lot::TYPE_FULL_CONTROL, 'created_by' => $this->actor->id]);
    $dossier = Dossier::create(['reference' => 'LIST-01', 'source' => 'lot', 'last_name' => 'Test', 'address' => '1 rue du Test', 'city' => 'Paris']);
    $problem = $dossier->operations()->forceCreate(['service_id' => $this->service->id, 'legacy_status' => 'PROBLÈME RENDEZ-VOUS']);
    $this->lot->appointments()->create(['customer_name' => 'Recherche distinctive', 'status' => LotAppointment::STATUS_PENDING]);
    $this->lot->appointments()->forceCreate(['customer_name' => 'Problème', 'status' => LotAppointment::STATUS_PENDING, 'dossier_operation_id' => $problem->id]);
    $this->lot->appointments()->create(['customer_name' => 'Téléphone', 'status' => LotAppointment::STATUS_CONTACT_PROCESSED]);

    $this->get(route('manager.lots', ['view' => 'list']))
        ->assertOk()->assertViewHas('currentView', 'list')
        ->assertViewHas('lots', fn ($lots) => $lots->total() === 2)
        ->assertSee('aria-label="Liste des lots"', false)
        ->assertSee('name="view" value="list"', false)
        ->assertSee('Aucun dossier');

    $this->get(route('manager.lots', ['view' => 'list', 'q' => 'Recherche distinctive']))
        ->assertOk()->assertViewHas('lots', fn ($lots) => $lots->total() === 1
            && $lots->first()['id'] === $this->lot->id
            && $lots->first()['appointments_count'] === 3
            && array_column($lots->first()['dossier_summary']['counts'], 'count', 'label') === [
                'Prise de RDV' => 1, 'Problème rendez-vous' => 1, 'Traité par téléphone' => 1,
            ])
        ->assertSee('1 Prise de RDV')->assertSee('1 Problème rendez-vous')->assertSee('1 Traité par téléphone')
        ->assertSee('data-lot-json="'.$this->lot->id.'"', false)
        ->assertSee(route('manager.lots.synthesis.show', $this->lot))
        ->assertDontSee($other->name);

    $this->get(route('manager.lots'))->assertOk()
        ->assertSee('1 Prise de RDV')->assertSee('1 problème(s) RDV')->assertSee('1 Traité par téléphone');
    $this->get(route('manager.lots', ['view' => 'dossiers']))->assertOk()->assertSee('Liste des lots');
    expect(Dossier::count())->toBe(1);
});

it('shows the latest scheduled visit still awaiting a visit rather than the last created appointment', function () {
    $tech = User::factory()->create(['role' => 2]);
    $createVisit = function (string $date, string $state, string $appointmentState = Appointment::STATUS_SCHEDULED, bool $deleted = false) use ($tech): void {
        static $index = 0;
        $dossier = Dossier::create(['reference' => 'VISITE-'.(++$index), 'source' => 'lot', 'last_name' => 'Test', 'address' => '1 rue du Test', 'city' => 'Paris']);
        $operation = $dossier->operations()->forceCreate(['service_id' => $this->service->id, 'legacy_status' => $state]);
        $appointment = Appointment::forceCreate([
            'technician_id' => $tech->id, 'created_by' => $this->actor->id, 'service_id' => $this->service->id,
            'dossier_operation_id' => $operation->id, 'customer_first_name' => 'Camille', 'customer_last_name' => 'Test',
            'customer_phone' => '0600000000', 'address' => '1 rue du Test', 'latitude' => 48.8, 'longitude' => 2.3,
            'starts_at' => $date.' 14:30:00', 'ends_at' => $date.' 15:30:00', 'duration_minutes' => 60,
            'status' => $appointmentState, 'deleted_at' => $deleted ? $date.' 12:00:00' : null,
        ]);
        $this->lot->appointments()->forceCreate(['customer_name' => 'Visite test', 'status' => LotAppointment::STATUS_PLACED,
            'appointment_id' => $appointment->id, 'dossier_operation_id' => $operation->id]);
    };

    $createVisit('2026-12-17', 'RDV ATTENTE VISITE');
    $createVisit('2026-12-16', 'RDV ATTENTE VISITE');
    $createVisit('2026-12-18', 'CONTROLE RT');
    $createVisit('2026-12-19', 'RDV ATTENTE VISITE', Appointment::STATUS_CANCELLED);
    $createVisit('2026-12-20', 'RDV ATTENTE VISITE', deleted: true);

    foreach ([[], ['view' => 'list']] as $query) {
        $this->get(route('manager.lots', $query))->assertOk()
            ->assertSee('Dernier RDV en attente de visite')
            ->assertSee('17/12/2026 14:30')
            ->assertSee('1 Contrôle RT')
            ->assertDontSee('18/12/2026 14:30')
            ->assertDontSee('19/12/2026 14:30')
            ->assertDontSee('20/12/2026 14:30');
    }

    $this->actingAs($tech)->get(route('manager.lots', ['view' => 'list']))->assertForbidden();
});
