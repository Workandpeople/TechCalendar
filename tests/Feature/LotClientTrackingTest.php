<?php

use App\Models\Appointment;
use App\Models\ExternalDelegataire;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\Service;
use App\Models\User;
use App\Services\Crm\ClientAccess;
use App\Services\Crm\LotClientTracking;
use App\Services\Crm\LotDossiers;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    $this->manager = User::factory()->create(['role' => 0]);
    $this->service = Service::create(['name' => 'Fiche fictive', 'type' => 'COFFRAC', 'average_duration_minutes' => 60]);
    $this->client = ExternalDelegataire::create(['name' => 'Client fictif', 'kind' => 'client', 'source' => 'native', 'external_id' => 'test-client', 'is_active' => true]);
    $this->delegataire = ExternalDelegataire::create(['name' => 'Délégataire fictif', 'kind' => 'delegataire', 'source' => 'native', 'external_id' => 'test-del', 'is_active' => true]);
    $this->lot = Lot::create(['name' => 'Lot partagé', 'created_by' => $this->manager->id, 'service_id' => $this->service->id, 'type' => Lot::TYPE_FULL_CONTROL,
        'delegataire_id' => $this->delegataire->id]);
    $this->clientUser = User::factory()->create(['role' => 3, 'admin' => false, 'external_client_id' => $this->client->id,
        'portal_enabled' => true, 'portal_permissions' => ClientAccess::defaults('client')]);
    $this->row = fn ($name, $siren) => $this->lot->appointments()->create(['customer_name' => $name, 'installer_name' => 'Professionnel test',
        'installer_siren' => $siren, 'address' => '1 rue du Test', 'city' => 'Paris', 'status' => LotAppointment::STATUS_PENDING]);
    $this->place = function (LotAppointment $row) {
        $operation = app(LotDossiers::class)->ensure($row);
        $appointment = Appointment::forceCreate(['technician_id' => $this->manager->id, 'service_id' => $this->service->id, 'created_by' => $this->manager->id,
            'dossier_operation_id' => $operation->id, 'status' => Appointment::STATUS_SCHEDULED, 'customer_first_name' => '', 'customer_last_name' => $row->customer_name,
            'customer_phone' => '', 'address' => $row->address, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(), 'duration_minutes' => 60]);
        app(LotDossiers::class)->attachPlacement($operation->dossier, $operation, $appointment);

        return $operation->dossier;
    };
});

it('gives a client only its opted-in professional rows after placement, in lists and direct access', function () {
    $shared = ($this->row)('Dossier partagé test', '111111111');
    $other = ($this->row)('Dossier autre SIREN', '222222222');
    $dossier = app(LotDossiers::class)->ensure($shared)->dossier;
    $otherDossier = ($this->place)($other);
    $key = hash('sha256', "Professionnel test\0".'111111111');
    $this->actingAs($this->manager)->patch(route('manager.lots.update', $this->lot), [
        'name' => $this->lot->name, 'type' => $this->lot->type, 'service_id' => $this->service->id,
        'client_tracking_enabled' => 1, 'tracking' => [$key => ['client_id' => $this->client->id, 'enabled' => 1]],
    ])->assertSessionHasNoErrors();

    $access = app(ClientAccess::class);
    expect($access->dossiers($this->clientUser)->count())->toBe(0);
    expect($access->lots($this->clientUser)->count())->toBe(0);
    expect($access->viewDossier($this->clientUser, $dossier))->toBeFalse();
    ($this->place)($shared);
    expect($access->dossiers($this->clientUser)->pluck('id')->all())->toBe([$dossier->id]);
    expect($access->viewDossier($this->clientUser, $dossier))->toBeTrue();
    expect($access->viewDossier($this->clientUser, $otherDossier))->toBeFalse();
    expect($access->lots($this->clientUser)->pluck('id')->all())->toBe([$this->lot->id]);
    expect($access->lotRows($this->lot->appointments()->getQuery(), $this->clientUser)->pluck('id')->all())->toBe([$shared->id]);
    $this->lot->update(['client_tracking_enabled' => false]);
    expect($access->viewDossier($this->clientUser, $dossier))->toBeFalse();
});

it('rejects assignments to a delegataire or a professional from another lot', function () {
    ($this->row)('Dossier test', '111111111');
    $payload = ['name' => $this->lot->name, 'type' => $this->lot->type, 'service_id' => $this->service->id, 'client_tracking_enabled' => 1];
    $key = app(LotClientTracking::class)->professionals($this->lot)->keys()->sole();
    $this->actingAs($this->manager)
        ->patchJson(route('manager.lots.update', $this->lot), $payload + ['tracking' => [$key => ['client_id' => $this->delegataire->id, 'enabled' => 1]]])
        ->assertUnprocessable()->assertJsonValidationErrors('tracking');
    $this->patchJson(route('manager.lots.update', $this->lot),
        $payload + ['tracking' => [str_repeat('f', 64) => ['client_id' => $this->client->id, 'enabled' => 1]]])
        ->assertUnprocessable()->assertJsonValidationErrors('tracking');
    expect($this->lot->refresh()->client_tracking_enabled)->toBeFalse();
});
