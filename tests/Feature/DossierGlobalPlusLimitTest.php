<?php

use App\Jobs\ExportDossierToGlobalPlus;
use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true, 'services.global_plus.api_url' => 'https://global-plus.test',
        'services.global_plus.api_key' => 'fake', 'services.global_plus.bureau_id' => 1035]);
    $this->freezeTime();
    Http::preventStrayRequests();
    Http::fake([
        'https://global-plus.test/api/Auth/token' => Http::response(['token' => 'fake-token']),
        'https://global-plus.test/api/Client/Liste' => Http::response([]),
        'https://global-plus.test/api/Entreprise/Liste' => Http::response([]),
        'https://global-plus.test/api/Auth/Controllers' => Http::response([]),
        'https://global-plus.test/api/VersionFormulaire/GetVersionFormulaires/true' => Http::response([]),
    ]);
    Bus::fake([ExportDossierToGlobalPlus::class]);

    $actor = User::factory()->create(['role' => 0, 'admin' => false]);
    $technician = User::factory()->create(['role' => 2]);
    $service = Service::create(['type' => 'BAR TH 171', 'name' => 'BAR TH 171', 'average_duration_minutes' => 60]);
    $dossier = Dossier::create(['reference' => 'TEST-GLOBAL-LIMIT', 'last_name' => 'Martin',
        'address' => '12 Rue Inspection', 'postal_code' => '60110', 'city' => 'Esches']);
    $operation = $dossier->operations()->create(['service_id' => $service->id]);
    $operation->appointments()->create([
        'technician_id' => $technician->id,
        'service_id' => $service->id,
        'created_by' => $actor->id,
        'status' => Appointment::STATUS_SCHEDULED,
        'customer_first_name' => 'Camille',
        'customer_last_name' => 'Martin',
        'customer_phone' => '0600000000',
        'address' => '12 Rue Inspection',
        'latitude' => 49.5,
        'longitude' => 2.5,
        'starts_at' => '2026-12-10 10:00:00',
        'ends_at' => '2026-12-10 11:00:00',
        'duration_minutes' => 60,
    ]);

    $this->globalPlusRoute = fn (string $action) => route('v2.dossiers.global-plus.'.$action, [$dossier, $operation]);
    $this->choices = ['version_formulaire_id' => 1, 'client_address_id' => 2, 'controller_id' => 3];
    $this->actingAs($actor);
});

it('allows sending even after both Global Plus read limits are reached', function () {
    $status = ($this->globalPlusRoute)('show');
    $references = ($this->globalPlusRoute)('references');
    foreach (range(1, 60) as $read) {
        $this->getJson($status)->assertOk();
    }
    $this->getJson($status)->assertTooManyRequests()->assertHeader('Retry-After', '60');

    foreach (range(1, 15) as $read) {
        $this->getJson($references)->assertOk();
    }
    $this->getJson($references)->assertTooManyRequests()->assertHeader('Retry-After', '60')
        ->assertJsonPath('retry_after', 60)
        ->assertJsonPath('message', 'Trop de consultations Global+. Réessayez dans 60 s.');

    $this->postJson(($this->globalPlusRoute)('store'), $this->choices)->assertAccepted();
    Bus::assertDispatchedTimes(ExportDossierToGlobalPlus::class, 1);
});

it('returns the remaining French wait without queuing a blocked send or blocking reads', function () {
    $send = ($this->globalPlusRoute)('store');
    foreach (range(1, 10) as $attempt) {
        $this->postJson($send)->assertUnprocessable();
    }

    $this->travel(20)->seconds();
    $this->postJson($send, $this->choices)->assertTooManyRequests()->assertHeader('Retry-After', '40')
        ->assertJsonPath('retry_after', 40)
        ->assertJsonPath('message', 'Limite de requêtes Global+ atteinte. Cette action n’a pas été exécutée. Réessayez dans 40 s.');
    Bus::assertNotDispatched(ExportDossierToGlobalPlus::class);
    $this->getJson(($this->globalPlusRoute)('show'))->assertOk()->assertJsonPath('can_send', true);
    $this->getJson(($this->globalPlusRoute)('references'))->assertOk();

    $this->travel(41)->seconds();
    $this->postJson($send, $this->choices)->assertAccepted();
    Bus::assertDispatchedTimes(ExportDossierToGlobalPlus::class, 1);
});
