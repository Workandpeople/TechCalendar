<?php

use App\Services\Admin\ConnectionDiagnostics;
use App\Services\Crm\DossierAddressInput;
use App\Services\IgnGeography;
use App\Services\MapboxAddressGeocoder;
use App\Services\MapboxDrivingRouteService;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['services.maps_provider' => 'ign', 'services.mapbox.token' => 'never-forward-this']);
    Http::preventStrayRequests();
    $this->feature = [
        'geometry' => ['type' => 'Point', 'coordinates' => [2.294597, 48.858819]],
        'properties' => [
            'id' => '75107_0306_00005', 'label' => '5 Avenue Anatole France 75007 Paris',
            'name' => '5 Avenue Anatole France', 'housenumber' => '5', 'type' => 'housenumber',
            'score' => 0.96, 'city' => 'Paris', 'postcode' => '75007',
        ],
    ];
    $this->route = ['distance' => 12000, 'duration' => 901, 'portions' => [['distance' => 12000, 'duration' => 901]]];
});

it('revalidates the selected IGN address without forwarding a token', function () {
    Http::fake(['data.geopf.fr/geocodage/search*' => Http::response(['features' => [$this->feature]])]);
    $geocoder = app(MapboxAddressGeocoder::class);
    $suggestion = $geocoder->suggestions('5 Avenue Anatole')[0];
    expect($suggestion)->toMatchArray(['id' => 'address.ign_75107_0306_00005', 'city' => 'Paris',
        'postal_code' => '75007', 'street_address' => '5 Avenue Anatole France']);
    $result = app(DossierAddressInput::class)->resolve([
        'address' => $suggestion['street_address'], 'postal_code' => '75007', 'city' => 'Paris',
        'mapbox_id' => $suggestion['id'],
    ], true);
    expect($result)->toMatchArray(['provider' => 'ign', 'latitude' => 48.858819, 'longitude' => 2.294597])
        ->and($geocoder->geocode($suggestion['label'], 'address.other')['latitude'])->toBeNull();
    Http::assertSentCount(3);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'access_token'));
});

it('refuses low confidence, a wrong house, or a different locality', function (array $changes) {
    $this->feature['properties'] = array_replace($this->feature['properties'], $changes);
    Http::fake(['data.geopf.fr/*' => Http::response(['features' => [$this->feature]])]);
    expect(app(MapboxAddressGeocoder::class)->geocode('5 Avenue Anatole France 75007 Paris')['latitude'])->toBeNull();
})->with([[['score' => 0.6]], [['housenumber' => '7']], [['postcode' => '69001']], [['city' => 'Lyon']], [['type' => 'municipality']]]);

it('keeps the scheduling margin and caches the road metrics between requests', function () {
    Http::fake(['data.geopf.fr/navigation/itineraire*' => Http::response($this->route)]);
    foreach ([1, 2] as $attempt) {
        expect((new MapboxDrivingRouteService)->estimate(48.85, 2.31, 48.86, 2.32))
            ->toMatchArray(['distance_km' => 12.0, 'duration_minutes' => 26, 'source' => 'ign']);
    }
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['start'] === '2.310000,48.850000'
        && $request['timeUnit'] === 'second' && $request['distanceUnit'] === 'meter' && ! isset($request['access_token']));
});

it('preserves the order of intermediates and the return to base', function () {
    $this->route['portions'] = array_fill(0, 3, ['distance' => 4000, 'duration' => 300]);
    Http::fake(['data.geopf.fr/navigation/*' => Http::response($this->route)]);
    $base = ['lat' => 48.85, 'lng' => 2.31];
    $route = app(IgnGeography::class)->route([$base, ['lat' => 48.86, 'lng' => 2.32], ['lat' => 48.87, 'lng' => 2.33], $base]);
    expect($route['legs'])->toHaveCount(3);
    Http::assertSent(fn ($request) => $request['intermediates'] === '2.320000,48.860000|2.330000,48.870000'
        && $request['start'] === $request['end']);
});

it('falls back locally on failure without calling Mapbox or caching the failure across requests', function () {
    Http::fake(['data.geopf.fr/navigation/*' => Http::sequence()->pushStatus(429)
        ->push(['distance' => 10, 'duration' => 1, 'portions' => []])->push($this->route)]);
    foreach (['fallback', 'fallback', 'ign'] as $source) {
        expect((new MapboxDrivingRouteService)->estimate(48.85, 2.31, 48.86, 2.32)['source'])->toBe($source);
    }
    Http::assertSentCount(3);
});

it('checks the live services in diagnostics and honours offline simulation', function () {
    Http::fake(['data.geopf.fr/geocodage/*' => Http::response(['features' => [$this->feature]]),
        'data.geopf.fr/navigation/*' => Http::response($this->route)]);
    expect(app(ConnectionDiagnostics::class)->run('mapbox')['status'])->toBe('ok');
    config(['simulation.enabled' => true, 'simulation.allow_external_apis' => false, 'services.mapbox.token' => null]);
    expect(IgnGeography::enabled())->toBeFalse()
        ->and(app(MapboxAddressGeocoder::class)->geocode('5 Avenue Anatole France 75007 Paris')['latitude'])->toBeNull();
    Http::assertSentCount(2);
});

it('enables the maps without loading the Mapbox SDK or embedding its token', function () {
    $this->withoutVite();
    expect(view('components.map-assets')->render())->toContain('window.crmMapsEnabled = true')
        ->not->toContain('api.mapbox.com', 'never-forward-this');
});
