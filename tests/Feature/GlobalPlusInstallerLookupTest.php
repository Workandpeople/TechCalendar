<?php

use App\Models\User;
use App\Services\GlobalPlus\GlobalPlusClient;
use App\Services\GlobalPlus\GlobalPlusInstallerLookup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    Http::preventStrayRequests();
    $this->actor = User::factory()->create(['role' => 1, 'admin' => false]);
    $this->siren = '123456789';
    $this->url = route('v2.global-plus.installers.lookup', ['siren' => $this->siren]);
    $this->catalogue = $this->mock(GlobalPlusClient::class);
    $this->company = ['siren' => $this->siren, 'nom_raison_sociale' => 'Installateur test', 'etat_administratif' => 'A',
        'siege' => ['adresse' => '10 RUE DE TEST 75001 PARIS', 'code_postal' => '75001', 'libelle_commune' => 'PARIS']];
});

it('finds an exact public SIREN, returns only the business fields and caches the result', function () {
    $this->catalogue->shouldReceive('isConfigured')->andReturnTrue();
    $this->catalogue->shouldReceive('installers')->andReturn([['siren' => '987654321', 'address_id' => 87, 'blocked' => false]]);
    Http::fake([GlobalPlusInstallerLookup::DIRECTORY_URL.'*' => Http::response(['results' => [
        ['siren' => '987654321', 'nom_complet' => 'Wrong business'], $this->company + ['dirigeants' => ['hidden fixture']],
    ]])]);

    $this->actingAs($this->actor)->getJson($this->url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['status' => 'public', 'installer' => [
            'name' => 'Installateur test', 'address' => '10 RUE DE TEST', 'postal_code' => '75001', 'city' => 'PARIS', 'phone' => null,
        ]]);
    $this->getJson($this->url)->assertOk();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->url() === GlobalPlusInstallerLookup::DIRECTORY_URL.'?q='.$this->siren
        && ! $request->hasHeader('Authorization'));
});

it('reuses the Global Plus catalogue instead of looking up an existing or blocked installer publicly', function (bool $blocked) {
    $this->catalogue->shouldReceive('isConfigured')->andReturnTrue();
    $this->catalogue->shouldReceive('installers')->andReturn([['siren' => '123 456 789', 'address_id' => 42, 'blocked' => $blocked]]);
    Http::fake();
    $this->actingAs($this->actor)->getJson($this->url)->assertOk()->assertExactJson($blocked
        ? ['status' => 'blocked'] : ['status' => 'catalogue', 'address_id' => 42]);
    Http::assertNothingSent();
})->with([false, true]);

it('does not expose a protected company or guess among several catalogue entries', function () {
    $this->catalogue->shouldReceive('isConfigured')->andReturnTrue();
    $this->catalogue->shouldReceive('installers')->once()->andReturn([
        ['siren' => $this->siren, 'address_id' => 42, 'blocked' => false],
        ['siren' => $this->siren, 'address_id' => 43, 'blocked' => false],
    ]);
    $this->catalogue->shouldReceive('installers')->once()->andReturn([]);
    Http::fake([GlobalPlusInstallerLookup::DIRECTORY_URL.'*' => Http::response(['results' => [$this->company + ['statut_diffusion' => 'P']]])]);
    $this->actingAs($this->actor)->getJson($this->url)->assertOk()->assertExactJson(['status' => 'multiple']);
    Http::assertNothingSent();
    $this->getJson($this->url)->assertOk()->assertExactJson(['status' => 'not_found']);
});

it('leaves manual entry available when the directory is unavailable and does not cache failures', function () {
    $this->catalogue->shouldReceive('isConfigured')->andReturnFalse();
    Http::fake([GlobalPlusInstallerLookup::DIRECTORY_URL.'*' => Http::sequence()->pushStatus(429)
        ->push(['results' => [$this->company]])]);
    $this->actingAs($this->actor)->getJson($this->url)->assertServiceUnavailable()
        ->assertJsonPath('message', 'Annuaire des Entreprises temporairement indisponible. Vous pouvez saisir les coordonnées à la main.');
    $this->getJson($this->url)->assertOk()->assertJsonPath('status', 'public');
    Http::assertSentCount(2);
});

it('restricts lookups to CRM staff and rejects malformed SIRENs without network calls', function () {
    $this->actingAs(User::factory()->create(['role' => 2, 'admin' => false]))->getJson($this->url)->assertForbidden();
    $this->actingAs($this->actor)->getJson(route('v2.global-plus.installers.lookup', ['siren' => '12345678X']))
        ->assertUnprocessable()->assertJsonValidationErrors('siren');
    Http::assertNothingSent();
});
