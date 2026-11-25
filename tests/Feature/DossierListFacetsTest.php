<?php

use App\Models\Dossier;
use App\Models\ExternalDelegataire;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['role' => 1, 'admin' => false]));
    $this->sheets = collect(['168', '104', '171'])->map(fn ($name) => Service::create(['name' => $name, 'type' => 'COFFRAC', 'average_duration_minutes' => 60]));
    $this->companies = collect(['Alpha', 'Beta'])->map(fn ($name) => ExternalDelegataire::create(['name' => $name, 'source' => 'native',
        'external_id' => $name, 'kind' => 'client', 'is_active' => true]));
    foreach (['RDV VISITE', 'RDV VISITE', 'RDV ATTENTE VISITE'] as $index => $status) {
        $dossier = Dossier::create(['reference' => 'FACET-'.$index, 'company_name' => 'Bénéficiaire '.$index, 'address' => 'Rue fictive', 'city' => 'Paris',
            'client_id' => $this->companies[$index === 2 ? 1 : 0]->id]);
        $dossier->operations()->create(['service_id' => $this->sheets[$index]->id])->forceFill(['legacy_status' => $status])->save();
        if ($index === 0) {
            $dossier->operations()->create(['service_id' => $this->sheets[2]->id])->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
        }
    }
});

afterEach(fn () => Http::assertNothingSent());

it('offers only matching status sheets on the same prestation and matching companies across all pages', function () {
    $this->get(route('v2.dossiers.index', ['status' => 'visited']))->assertOk()
        ->assertViewHas('services', fn ($rows) => $rows->pluck('id')->sort()->values()->all() === $this->sheets->take(2)->pluck('id')->sort()->values()->all())
        ->assertViewHas('delegataires', fn ($rows) => $rows->pluck('id')->all() === [$this->companies[0]->id]);
    $this->getJson(route('v2.dossiers.index', ['status' => 'visited']))->assertOk()->assertJsonCount(2, 'filter_options.services')
        ->assertJsonCount(1, 'filter_options.delegataires');
    $this->getJson(route('v2.dossiers.index'))->assertOk()->assertJsonCount(3, 'filter_options.services')->assertJsonCount(2, 'filter_options.delegataires');
});

it('retains selected empty options so stale filters can be explicitly removed', function () {
    $this->getJson(route('v2.dossiers.index', ['status' => 'visited', 'service_ids' => [$this->sheets[2]->id], 'company_ids' => [$this->companies[1]->id]]))
        ->assertOk()->assertJsonPath('total', 0)->assertJsonPath('filter_options.services.0.id', $this->sheets[2]->id)
        ->assertJsonPath('filter_options.delegataires.0.id', $this->companies[1]->id);
});
