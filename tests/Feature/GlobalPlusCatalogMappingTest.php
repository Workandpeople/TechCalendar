<?php

use App\Models\ExternalDelegataire;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true, 'services.global_plus.api_url' => 'https://directory.test',
        'services.global_plus.api_key' => 'fake', 'services.global_plus.bureau_id' => 1035]);
    $this->actor = User::factory()->create(['role' => 0, 'must_change_password' => false]);
    $this->organisation = ExternalDelegataire::create(['source' => 'native', 'external_id' => 'organisation-test',
        'kind' => 'client', 'name' => 'Organisation CRM', 'is_active' => true]);
    $this->service = Service::create(['type' => Service::TYPE_COFFRAC, 'name' => 'Fiche CRM', 'average_duration_minutes' => 30]);
    Http::preventStrayRequests();
    Http::fake([
        'https://directory.test/api/Auth/token' => Http::response(['token' => 'fake-test-token']),
        'https://directory.test/api/Client/Liste' => Http::response([['adresseClient' => [
            'id' => 700, 'raisonSociale' => 'Client distant', 'adresse' => 'Rue de test', 'email' => 'private@example.test',
        ]]]),
        'https://directory.test/api/VersionFormulaire/GetVersionFormulaires/true' => Http::response([[
            'versionFormulaireId' => 3310, 'libelle' => 'Fiche distante', 'codeRapport' => 'BAR TH 171',
        ]]),
        'https://other-directory.test/api/Auth/token' => Http::response(['token' => 'fake-other-token']),
        'https://other-directory.test/api/Client/Liste' => Http::response([['adresseClient' => [
            'id' => 700, 'raisonSociale' => 'Autre client distant',
        ]]]),
    ]);
});

it('manages the Global Plus mapping independently of organisation settings', function (string $kind) {
    $this->organisation->update(['kind' => $kind]);
    $this->actingAs($this->actor)->get(route('manager.clients.edit', $this->organisation))->assertOk()->assertSee('Liaison Global+');
    Http::assertNothingSent();

    $url = route('manager.clients.global-plus', $this->organisation);
    $scope = $this->getJson($url)->assertOk()
        ->assertJsonPath('mapping', null)->assertJsonPath('options.0.label', 'Client distant · Rue de test (#700)')
        ->assertDontSee('private@example.test')->json('scope');
    $this->putJson($url, ['remote_id' => 700, 'scope' => $scope])->assertOk()->assertJsonPath('mapping.id', 700);
    expect($this->organisation->refresh()->global_plus_mapping['id'])->toBe(700)
        ->and($this->organisation->kind)->toBe($kind);
    $this->getJson($url)->assertOk()->assertJsonPath('mapping.available', true);
    $this->putJson($url, [])->assertUnprocessable();
    $this->putJson($url, ['remote_id' => null])->assertOk()->assertJsonPath('mapping', null);
    expect($this->organisation->refresh()->global_plus_mapping)->toBeNull();
    Http::assertSentCount(2);
})->with(['client', 'delegataire']);

it('lists active Global Plus form versions and refuses an unknown version without changing the saved mapping', function () {
    $this->actingAs($this->actor)->get(route('manager.services'))->assertOk()->assertSee('Liaison Global+')->assertSee('data-global-plus-mapping-url', false);
    Http::assertNothingSent();
    $url = route('manager.services.global-plus', $this->service);
    $scope = $this->getJson($url)->assertOk()->assertJsonPath('options.0.id', 3310)->json('scope');
    $this->putJson($url, ['remote_id' => 3310, 'scope' => $scope])->assertOk()->assertJsonPath('mapping.id', 3310);
    $this->putJson($url, ['remote_id' => 700, 'scope' => $scope])->assertUnprocessable()->assertJsonValidationErrors('remote_id');
    expect($this->service->refresh()->global_plus_mapping['id'])->toBe(3310);
    Http::assertSentCount(2);
});

it('rejects stale choices across environments even if both directories contain the same id', function () {
    $url = route('manager.clients.global-plus', $this->organisation);
    $scope = $this->actingAs($this->actor)->getJson($url)->assertOk()->json('scope');
    $this->putJson($url, ['remote_id' => 700, 'scope' => $scope])->assertOk();
    config(['services.global_plus.api_url' => 'https://other-directory.test']);

    $newScope = $this->getJson($url)->assertOk()->assertJsonPath('mapping.available', false)
        ->assertJsonPath('options.0.label', 'Autre client distant (#700)')->json('scope');
    $this->putJson($url, ['remote_id' => 700, 'scope' => $scope])->assertUnprocessable()->assertJsonValidationErrors('remote_id');
    expect($this->organisation->refresh()->global_plus_mapping['scope'])->toBe($scope);
    $this->putJson($url, ['remote_id' => 700, 'scope' => $newScope])->assertOk()->assertJsonPath('mapping.available', true);
    Http::assertSent(fn ($request) => $request->url() === 'https://other-directory.test/api/Client/Liste'
        && $request->hasHeader('Authorization', 'Bearer fake-other-token'));
});

it('keeps the catalog private to internal managers', function (int $role) {
    $this->actingAs(User::factory()->create(['role' => $role, 'admin' => false, 'must_change_password' => false,
        'portal_enabled' => $role === User::ROLE_EXTERNAL, 'external_client_id' => $role === User::ROLE_EXTERNAL ? $this->organisation->id : null]));
    foreach ([route('manager.clients.global-plus', $this->organisation), route('manager.services.global-plus', $this->service)] as $url) {
        $this->getJson($url)->assertForbidden();
        $this->putJson($url, ['remote_id' => null])->assertForbidden();
    }
    Http::assertNothingSent();
})->with([1, 2, User::ROLE_EXTERNAL]);
