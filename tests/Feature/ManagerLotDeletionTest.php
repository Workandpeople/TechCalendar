<?php

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\DossierSms;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\Service;
use App\Models\User;
use App\Services\Crm\LotDossiers;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    $this->manager = User::factory()->create(['role' => 0, 'admin' => false]);
    $this->service = Service::create(['name' => 'Fiche contrôle test', 'type' => Service::TYPE_COFFRAC, 'average_duration_minutes' => 60]);
    $this->makeLot = fn (string $name) => Lot::create(['name' => $name, 'created_by' => $this->manager->id,
        'type' => Lot::TYPE_FULL_CONTROL, 'service_id' => $this->service->id]);
    $this->lot = ($this->makeLot)('LOT 327');
    $this->makeRow = fn (Lot $lot, array $attributes = []) => $lot->appointments()->create([
        'customer_name' => 'Client fictif', 'address' => '12 rue Test', 'status' => LotAppointment::STATUS_PENDING, ...$attributes,
    ]);
    $this->deleteLot = fn (User $actor) => $this->actingAs($actor)->from(route('manager.lots'))->delete(route('manager.lots.destroy', $this->lot));
});

it('removes pending dossiers of the deleted lot without targeting another dossier by its name', function () {
    $row = ($this->makeRow)($this->lot);
    $dossier = app(LotDossiers::class)->prepare($row)->dossier;
    $dossier->comments()->create(['kind' => 'comment', 'body' => 'Historique à conserver']);
    $other = Dossier::create(['reference' => 'NOT-THIS-LOT', 'source' => 'native', 'legacy_lot_name' => $this->lot->name,
        'address' => '20 rue Test', 'city' => 'Paris']);

    ($this->deleteLot)($this->manager)->assertRedirect(route('manager.lots'))->assertSessionHasNoErrors();

    $this->assertDatabaseMissing('lots', ['id' => $this->lot->id]);
    $this->assertDatabaseMissing('lot_appointments', ['id' => $row->id]);
    $this->assertSoftDeleted($dossier);
    $this->assertNotSoftDeleted($other);
    expect($dossier->fresh()->deleted_by)->toBe($this->manager->id)
        ->and($dossier->activities()->where('kind', 'dossier_deleted')->sole()->client_visible)->toBeFalse()
        ->and($dossier->comments()->count())->toBe(1);
});

it('finds a dossier linked via the placed appointment and keeps the visit record in history', function () {
    $admin = User::factory()->create(['role' => 0, 'admin' => true]);
    $tech = User::factory()->create(['role' => 2, 'admin' => false]);
    $dossier = Dossier::create(['source' => 'native', 'reference' => 'APPOINTMENT-LINK', 'address' => '12 rue Test', 'city' => 'Paris']);
    $operation = $dossier->operations()->create(['service_id' => $this->service->id]);
    $appointment = Appointment::forceCreate(['technician_id' => $tech->id, 'service_id' => $this->service->id,
        'dossier_operation_id' => $operation->id, 'created_by' => $admin->id,
        'customer_first_name' => 'Client', 'customer_last_name' => 'Test', 'customer_phone' => '', 'address' => '12 rue Test',
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(), 'duration_minutes' => 60]);
    ($this->makeRow)($this->lot, ['appointment_id' => $appointment->id, 'status' => LotAppointment::STATUS_PLACED]);

    ($this->deleteLot)($this->manager)->assertSessionHasErrors('lot');
    $this->assertNotSoftDeleted($dossier);
    ($this->deleteLot)($admin)->assertSessionHasNoErrors();

    $this->assertSoftDeleted($appointment);
    $this->assertSoftDeleted($dossier);
    $this->assertDatabaseHas('dossier_operations', ['id' => $operation->id]);
});

it('blocks the whole deletion if a dossier is shared or still has an outbound delivery', function (string $blocker) {
    $first = app(LotDossiers::class)->prepare(($this->makeRow)($this->lot))->dossier;
    $operation = app(LotDossiers::class)->prepare(($this->makeRow)($this->lot));
    if ($blocker === 'shared') {
        ($this->makeRow)(($this->makeLot)('AUTRE LOT'))->forceFill(['dossier_operation_id' => $operation->id])->save();
    } else {
        DossierSms::create(['dossier_id' => $operation->dossier_id, 'requested_by' => $this->manager->id,
            'recipient' => '33600000000', 'body' => 'Test', 'mode' => 'simulation', 'status' => 'queued',
            'submission_token' => str_repeat('a', 36), 'fingerprint' => str_repeat('b', 64)]);
    }

    ($this->deleteLot)($this->manager)->assertSessionHasErrors($blocker === 'shared' ? 'lot' : 'dossier');

    $this->assertDatabaseHas('lots', ['id' => $this->lot->id]);
    $this->assertNotSoftDeleted($first);
    $this->assertNotSoftDeleted($operation->dossier);
    expect($first->activities()->where('kind', 'dossier_deleted')->count())->toBe(0);
})->with(['shared', 'delivery']);
