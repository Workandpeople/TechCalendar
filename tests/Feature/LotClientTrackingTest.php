<?php

use App\Models\Appointment;
use App\Models\Dossier;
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
    $sameProfessional = ($this->row)('Autre dossier du même professionnel', '111111111');
    $other = ($this->row)('Dossier autre SIREN', '222222222');
    $dossier = app(LotDossiers::class)->ensure($shared)->dossier;
    $otherDossier = ($this->place)($other);
    $key = hash('sha256', "Professionnel test\0".'111111111');
    $this->actingAs($this->manager)->patch(route('manager.lots.update', $this->lot), [
        'name' => $this->lot->name, 'type' => $this->lot->type, 'service_id' => $this->service->id,
        'client_tracking_enabled' => 1, 'tracking' => [$key => ['client_id' => $this->client->id, 'enabled' => 1]],
    ])->assertSessionHasNoErrors();

    $this->get(route('v2.dossiers.show', $dossier))->assertOk()
        ->assertViewHas('lotTrackingClient', fn ($client) => $client?->is($this->client))
        ->assertSee('Client attribué par le suivi du lot');
    $this->get(route('v2.dossiers.edit', $dossier))->assertOk()
        ->assertSee('Client hérité du suivi du lot');
    $this->get(route('v2.dossiers.show', $sameProfessional->fresh()->crmOperation->dossier))->assertOk()
        ->assertViewHas('lotTrackingClient', fn ($client) => $client?->is($this->client));
    $this->get(route('v2.dossiers.show', $otherDossier))->assertOk()
        ->assertViewHas('lotTrackingClient', fn ($client) => $client === null);
    expect($dossier->fresh()->client_id)->toBeNull()->and($dossier->fresh()->delegataire_id)->toBe($this->delegataire->id);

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
    $this->get(route('v2.dossiers.show', $dossier))->assertOk()
        ->assertViewHas('lotTrackingClient', fn ($client) => $client === null);
});

it('honours a reassignment, a disabled group and a direct client without changing portal access', function () {
    $row = ($this->row)('Dossier test', '111111111');
    $dossier = ($this->place)($row);
    $key = app(LotClientTracking::class)->professionals($this->lot)->keys()->sole();
    $otherClient = ExternalDelegataire::create(['name' => 'Client direct', 'kind' => 'client', 'source' => 'native', 'external_id' => 'other-client', 'is_active' => true]);
    $payload = ['name' => $this->lot->name, 'type' => $this->lot->type, 'service_id' => $this->service->id, 'client_tracking_enabled' => 1];
    $assign = fn ($client, bool $enabled) => $this->actingAs($this->manager)->patch(route('manager.lots.update', $this->lot),
        $payload + ['tracking' => [$key => ['client_id' => $client->id, 'enabled' => $enabled]]])->assertSessionHasNoErrors();
    $tracking = app(LotClientTracking::class);
    $access = app(ClientAccess::class);

    $assign($this->client, true);
    expect($tracking->assignedClient($dossier)?->is($this->client))->toBeTrue();
    $assign($otherClient, true);
    expect($tracking->assignedClient($dossier)?->is($otherClient))->toBeTrue()
        ->and($access->viewDossier($this->clientUser, $dossier))->toBeFalse();
    $assign($this->client, false);
    expect($tracking->assignedClient($dossier))->toBeNull()
        ->and($access->viewDossier($this->clientUser, $dossier))->toBeFalse();
    $assign($this->client, true);
    $dossier->update(['client_id' => $otherClient->id]);
    $this->get(route('v2.dossiers.show', $dossier))->assertOk()
        ->assertViewHas('lotTrackingClient', fn ($client) => $client === null)
        ->assertDontSee('Client attribué par le suivi du lot');
    expect($dossier->fresh()->client_id)->toBe($otherClient->id)
        ->and($access->viewDossier($this->clientUser, $dossier))->toBeFalse();
});

it('shows the tracked client on a manually attached CRM dossier without granting portal access', function () {
    $row = ($this->row)('Dossier CRM rattaché', '111111111');
    $dossier = Dossier::create(['reference' => 'CRM-RATTACHE', 'source' => 'native', 'address' => 'Rue du Test', 'city' => 'Paris',
        'delegataire_id' => $this->delegataire->id]);
    $operation = $dossier->operations()->create(['service_id' => $this->service->id]);
    $row->forceFill(['source' => LotAppointment::SOURCE_CRM_LINK, 'dossier_operation_id' => $operation->id])->save();
    $key = app(LotClientTracking::class)->professionals($this->lot)->keys()->sole();

    $this->actingAs($this->manager)->patch(route('manager.lots.update', $this->lot), [
        'name' => $this->lot->name, 'type' => $this->lot->type, 'service_id' => $this->service->id,
        'client_tracking_enabled' => 1, 'tracking' => [$key => ['client_id' => $this->client->id, 'enabled' => 1]],
    ])->assertSessionHasNoErrors();
    ($this->place)($row);
    $this->get(route('v2.dossiers.show', $dossier))->assertOk()
        ->assertViewHas('lotTrackingClient', fn ($client) => $client?->is($this->client));
    expect(app(ClientAccess::class)->viewDossier($this->clientUser, $dossier))->toBeFalse();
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
