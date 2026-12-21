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

it('computes advanced options on demand without double counting operations or hiding alternatives', function () {
    $owner = User::factory()->create(['role' => 0]);
    $first = Dossier::firstWhere('reference', 'FACET-0');
    $first->forceFill(['postal_code' => '20000', 'planning_user_id' => $owner->id, 'billing_review_required' => true])->save();
    $first->operations()->update(['legacy_service_name' => 'SAV test']);
    Dossier::where('reference', 'FACET-1')->update(['postal_code' => '97100']);
    $url = route('v2.dossiers.index', ['status' => 'visited']);
    $this->getJson($url)->assertOk()->assertJsonPath('filter_options.planningCounts.'.$owner->id, 1);
    $headers = ['X-Dossier-Facets' => 'advanced'];
    $this->getJson($url, $headers)->assertOk()->assertJsonMissingPath('results')
        ->assertJsonPath('department.2A', 1)->assertJsonPath('department.971', 1)
        ->assertJsonPath('section.corse', 1)->assertJsonPath('section.sav', 1)
        ->assertJsonPath('section.domtom', 1)->assertJsonPath('planning.unlinked', 2)
        ->assertJsonPath('billing.review', 1)->assertJsonPath('billing.unbilled', 1);
    $this->getJson($url.'&section=sav', $headers)->assertOk()
        ->assertJsonPath('section.domtom', 1)->assertJsonMissingPath('department.971')
        ->assertJsonPath('planning.unlinked', 1);
});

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

it('keeps only active matching companies, including both roles and dossiers without a sheet', function () {
    Dossier::query()->where('reference', 'FACET-2')->delete();
    $company = ExternalDelegataire::create(['source' => 'native', 'external_id' => 'gamma', 'name' => 'Gamma', 'kind' => 'delegataire']);
    Dossier::create(['reference' => 'NO-SHEET', 'delegataire_id' => $company->id, 'company_name' => 'Test', 'address' => 'Rue', 'city' => 'Paris']);
    $this->getJson(route('v2.dossiers.index'))->assertOk()
        ->assertJsonCount(2, 'filter_options.delegataires')->assertJsonPath('filter_options.delegataires.1.id', $company->id);
    Dossier::where('reference', 'FACET-1')->update(['delegataire_id' => $company->id]);
    $this->getJson(route('v2.dossiers.index', ['status' => 'visited']))->assertOk()
        ->assertJsonCount(2, 'filter_options.delegataires')->assertJsonCount(2, 'filter_options.services');
});
