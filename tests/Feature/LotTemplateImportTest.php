<?php

use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\LotImportPreview;
use App\Models\Service;
use App\Models\User;
use App\Services\LotAddressNormalizer;
use App\Services\LotExcelImportService;
use App\Services\LotImportConfirmationService;
use App\Services\LotImportLocation;
use App\Services\LotImportPreviewProcessor;
use App\Services\LotImportPreviewRowUpdateService;
use App\Services\LotSpreadsheetExtractor;
use App\Services\LotTemplateMapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\LotTemplateFile;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.openai.api_key' => null, 'services.mapbox.token' => 'test-mapbox']);
    Http::preventStrayRequests();
});

it('logs actionable OpenAI failures without exposing addresses credentials or raw provider errors', function () {
    config(['services.openai.api_key' => 'private-key']);
    Log::spy();
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'private-key should not be logged']], 401, ['x-request-id' => 'req-test'])]);
    $result = app(LotAddressNormalizer::class)->normalize([['address' => '12 RUE DU TEST', 'company_name' => 'Private customer']]);
    expect($result[0]['address'])->toBe('12 RUE DU TEST');
    Log::shouldHaveReceived('warning')->once()->withArgs(function ($message, $context) {
        expect($context['http_status'])->toBe(401)->and($context['request_id'])->toBe('req-test')
            ->and(json_encode($context))->not->toContain('private-key', '12 RUE DU TEST', 'Private customer');

        return true;
    });
});

it('reports skipped AI cleaning when the key is absent without sending data', function () {
    Log::spy();
    app(LotAddressNormalizer::class)->normalize([['address' => '12 RUE DU TEST']]);
    Http::assertNothingSent();
    Log::shouldHaveReceived('notice')->once()->withArgs(fn ($message, $context) => str_contains($message, 'clé OpenAI absente') && $context['addresses_count'] === 1);
});

it('uses the same template columns for every row without borrowing the installer identity', function () {
    $file = LotTemplateFile::upload([
        LotTemplateFile::row(),
        LotTemplateFile::row([0 => 'REF-2', 8 => 'Autre beneficiaire', 13 => 'Autre installateur']),
        LotTemplateFile::row([0 => 'REF-3', 1 => '', 2 => '', 8 => '']),
    ]);
    $rows = app(LotSpreadsheetExtractor::class)->extract($file);
    $result = app(LotTemplateMapper::class)->normalize($rows)['appointments'];
    expect($result)->toHaveCount(3)
        ->and($result[0]['company_name'])->toBe('Beneficiaire SAS')
        ->and($result[0]['installer_name'])->toBe('Installateur SAS')
        ->and($result[0]['installer_siren'])->toBe('348808007')
        ->and($result[0]['customer_first_name'])->toBe('Camille')
        ->and($result[0]['customer_last_name'])->toBe('MARTIN')
        ->and($result[0]['customer_phone'])->toBe('0608637781')
        ->and($result[0]['postal_code'])->toBe('60110')
        ->and($result[0]['beneficiary_postal_code'])->toBe('75002')
        ->and($result[1]['company_name'])->toBe('Autre beneficiaire')
        ->and($result[1]['installer_name'])->toBe('Autre installateur')
        ->and($result[2]['company_name'])->toBeNull()
        ->and($result[2]['customer_name'])->toBe('Client à qualifier')
        ->and($result[2]['warnings'])->not->toBeEmpty();
    Http::assertNothingSent();
});

it('rejects shifted template columns rather than guessing them', function () {
    $data = array_combine(LotTemplateMapper::HEADERS, LotTemplateFile::row());
    $keys = array_keys($data);
    [$keys[8], $keys[13]] = [$keys[13], $keys[8]];
    expect(fn () => app(LotTemplateMapper::class)->normalize(collect([
        ['row_number' => 2, 'data' => array_combine($keys, array_values($data))],
    ])))->toThrow(RuntimeException::class, 'Colonne I attendue');
    Http::assertNothingSent();
});

it('numbers only pairs for the same beneficiary and full address without changing original cells', function () {
    $appointments = app(LotTemplateMapper::class)->normalize(app(LotSpreadsheetExtractor::class)->extract(LotTemplateFile::upload([
        LotTemplateFile::row([0 => 'PAIR-1', 8 => '']),
        LotTemplateFile::row([0 => 'PAIR-2', 4 => '60 110', 8 => '']),
        LotTemplateFile::row([0 => 'OTHER-ADDRESS', 3 => '15 rue Exemple', 8 => '']),
        LotTemplateFile::row([0 => 'OTHER-PERSON', 2 => 'Dominique', 8 => '']),
        LotTemplateFile::row([0 => 'NUMBERED-1', 1 => 'COLIN 1']),
        LotTemplateFile::row([0 => 'NUMBERED-2', 1 => 'COLIN 2']),
        LotTemplateFile::row([0 => 'PARTIAL-1', 1 => 'ORION 2']),
        LotTemplateFile::row([0 => 'PARTIAL-2', 1 => 'ORION']),
        LotTemplateFile::row([0 => 'TRIPLE-1', 1 => 'GABIN']),
        LotTemplateFile::row([0 => 'TRIPLE-2', 1 => 'GABIN']),
        LotTemplateFile::row([0 => 'TRIPLE-3', 1 => 'GABIN']),
    ])))['appointments'];

    expect(array_column($appointments, 'customer_last_name'))->toBe([
        'MARTIN 1', 'MARTIN 2', 'MARTIN', 'MARTIN', 'COLIN 1', 'COLIN 2', 'ORION 2', 'ORION 1', 'GABIN', 'GABIN', 'GABIN',
    ])->and($appointments[0]['customer_name'])->toBe('Camille MARTIN 1')
        ->and($appointments[0]['internal_reference'])->toBe('PAIR-1')
        ->and($appointments[0]['raw_payload'][LotTemplateMapper::HEADERS[1]])->toBe('MARTIN');
    Http::assertNothingSent();
});

it('sends only unique addresses to AI and preserves every other field', function () {
    config(['services.openai.api_key' => 'fake-key']);
    $appointments = app(LotTemplateMapper::class)->normalize(app(LotSpreadsheetExtractor::class)->extract(
        LotTemplateFile::upload([LotTemplateFile::row([9 => '12 RUE DE LARGILIERE-000 AB 0152']), LotTemplateFile::row([9 => ''])]),
    ))['appointments'];
    Http::fake(['api.openai.com/*' => Http::response(['output_text' => json_encode([
        'addresses' => [['id' => 0, 'address' => '12 RUE DE LARGILIERE']],
    ])])]);
    $result = app(LotAddressNormalizer::class)->normalize($appointments);
    expect($result[0]['address'])->toBe('12 RUE DE LARGILIERE')
        ->and($result[0]['beneficiary_address'])->toBe('12 RUE DE LARGILIERE');
    foreach ($appointments as $i => $appointment) {
        foreach (array_diff(array_keys($appointment), ['address', 'address_line', 'beneficiary_address']) as $field) {
            expect($result[$i][$field])->toBe($appointment[$field]);
        }
    }
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => json_decode($request['input'][1]['content'], true) === [
        ['id' => 0, 'address' => '12 RUE DE LARGILIERE'],
    ]);
});

it('falls back safely when AI times out or returns an unsafe address', function ($failure) {
    config(['services.openai.api_key' => 'fake-key']);
    Http::fake(fn () => $failure === 'timeout'
        ? throw new ConnectionException('timeout')
        : Http::response(['output_text' => json_encode(['addresses' => match ($failure) {
            'duplicate' => [['id' => 0, 'address' => '12 RUE'], ['id' => 0, 'address' => '12 RUE']],
            'incomplete' => [],
            'different' => [['id' => 0, 'address' => '99 RUE AILLEURS']],
            'too-short' => [['id' => 0, 'address' => '12']],
        }])])
    );
    $result = app(LotAddressNormalizer::class)->normalize([['address' => '12 RUE DE LARGILIERE-000 AB 0152', 'company_name' => 'Client']]);
    expect($result)->toHaveCount(1)
        ->and($result[0]['address'])->toBe('12 RUE DE LARGILIERE')
        ->and($result[0]['company_name'])->toBe('Client');
})->with(['timeout', 'duplicate', 'incomplete', 'different', 'too-short']);

it('previews and confirms a template with deduplicated inspection geocoding and no AI dependency', function () {
    Storage::fake('local');
    $file = LotTemplateFile::upload([
        LotTemplateFile::row([4 => "\u{00A0}60 110\u{00A0}", 10 => "75\u{202F}002"]),
        LotTemplateFile::row([0 => 'REF-2']),
    ]);
    $path = $file->store('lot-import-previews', 'local');
    Http::fake(['api.mapbox.com/*' => Http::response(['features' => [[
        'id' => 'address.1', 'center' => [2.5, 49.5], 'place_name' => '12 RUE DE LARGILIERE 60110 ESCHES', 'relevance' => 1,
        'place_type' => ['address'], 'text' => 'RUE DE LARGILIERE', 'address' => '12',
        'context' => [['id' => 'postcode.1', 'text' => '60110'], ['id' => 'place.1', 'text' => 'Esches']],
    ]]])]);
    $preview = LotImportPreview::create([
        'uuid' => (string) Str::uuid(), 'status' => LotImportPreview::STATUS_PENDING,
        'type' => Lot::TYPE_FULL_CONTROL, 'name' => 'Lot standard', 'delegataire' => 'Delegataire choisi',
        'original_filename' => 'lot-modele.csv', 'original_file_disk' => 'local', 'original_file_path' => $path,
        'created_by' => User::factory()->create()->id,
    ]);
    app(LotImportPreviewProcessor::class)->process($preview);
    $preview->refresh();
    expect($preview->status)->toBe(LotImportPreview::STATUS_COMPLETED)
        ->and($preview->normalized_rows)->toBe(2)
        ->and($preview->payload['appointments'][0]['postal_code'])->toBe('60110')
        ->and($preview->payload['appointments'][0]['beneficiary_postal_code'])->toBe('75002')
        ->and($preview->payload['appointments'][0]['warnings'])->toBe([]);
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['q'] === '12 RUE DE LARGILIERE 60110 ESCHES'
        && $request['permanent'] === 'true');
    $lot = app(LotImportConfirmationService::class)->confirm($preview, [2, 3]);
    $appointment = $lot->appointments()->orderBy('row_number')->first();
    expect($lot->appointments()->count())->toBe(2)
        ->and($lot->appointments()->orderBy('row_number')->pluck('customer_last_name')->all())->toBe(['MARTIN 1', 'MARTIN 2'])
        ->and($lot->delegataire)->toBe('Delegataire choisi')
        ->and($appointment->internal_reference)->toBe('ALVEA-ACT-1616542/OP-2261616')
        ->and($appointment->customer_email)->toBe('beneficiaire@example.test')
        ->and($appointment->beneficiary_address)->toBe('10 Rue du Siege')
        ->and($appointment->beneficiary_city)->toBe('Paris')
        ->and($appointment->postal_code)->toBe('60110')
        ->and($appointment->beneficiary_postal_code)->toBe('75002')
        ->and($appointment->installer_siren)->toBe('348808007')
        ->and($appointment->ai_confidence)->toBeNull();
    $appointment->update(['source' => 'coffrac', 'external_reference' => '16013']);
    expect($appointment->refresh()->internalReference())->toBe('ALVEA-ACT-1616542/OP-2261616');
});

it('preserves rows and allows the confirmed commune fallback without import warnings', function () {
    config(['crm.v2_enabled' => true]);
    Storage::fake('local');
    $file = LotTemplateFile::upload([
        LotTemplateFile::row([4 => "60\u{202F}110"]),
        LotTemplateFile::row([0 => 'REF-2', 3 => '13 RUE INCONNUE']),
        LotTemplateFile::row([0 => 'REF-3', 3 => '']),
        LotTemplateFile::row([0 => 'REF-4', 5 => 'Ville sans correspondance']),
    ]);
    Http::fake([
        'api.mapbox.com/*' => Http::response(['features' => []]),
        'geo.api.gouv.fr/communes*' => Http::response([
            ['code' => '60218', 'nom' => 'Esches', 'codesPostaux' => ['60110'], 'centre' => ['type' => 'Point', 'coordinates' => [2.16, 49.22]]],
        ]),
    ]);
    $service = Service::create(['type' => Service::TYPE_COFFRAC, 'name' => 'Prestation test', 'average_duration_minutes' => 60]);
    $preview = LotImportPreview::create([
        'uuid' => (string) Str::uuid(), 'status' => LotImportPreview::STATUS_PENDING,
        'type' => Lot::TYPE_FULL_CONTROL, 'name' => 'Lot adresse inconnue', 'service_id' => $service->id,
        'original_filename' => 'lot-modele.csv', 'original_file_disk' => 'local',
        'original_file_path' => $file->store('lot-import-previews', 'local'),
        'created_by' => User::factory()->create()->id,
    ]);
    app(LotImportPreviewProcessor::class)->process($preview);
    $rows = $preview->refresh()->payload['appointments'];
    expect($rows)->toHaveCount(4)
        ->and($rows[0]['address'])->toBe('12 RUE DE LARGILIERE')
        ->and($rows[1]['address'])->toBe('13 RUE INCONNUE')
        ->and($rows[2]['address'])->toBe('60110 ESCHES')
        ->and($rows[2]['address_line'])->toBeNull()
        ->and($rows[3]['location_warnings'])->toBe([LotImportLocation::FAILED_WARNING])
        ->and($rows[3]['latitude'])->toBeNull();
    foreach (array_slice($rows, 0, 3) as $row) {
        expect($row['warnings'])->toBe([])
            ->and($row['location_review'])->toBeNull()
            ->and(LotImportLocation::acceptedMode($row))->toBe('city');
    }
    expect(Http::recorded()->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_HOST))->all())->toBe([
        'api.mapbox.com', 'geo.api.gouv.fr', 'api.mapbox.com', 'api.mapbox.com',
    ]);
    $confirmation = app(LotImportConfirmationService::class);
    expect(fn () => $confirmation->confirm($preview, [2, 3, 4, 5]))->toThrow(RuntimeException::class, 'warning');
    $lot = $confirmation->confirm($preview, [2, 3, 4]);
    expect($lot->appointments)->toHaveCount(3);
    foreach ($lot->appointments as $appointment) {
        expect($appointment->status)->toBe(LotAppointment::STATUS_PENDING)
            ->and(LotImportLocation::planningMetadata($appointment)['location_precision'])->toBe('city')
            ->and($appointment->crmOperation->dossier->inspection_geocode['precision'])->toBe('city');
    }
});

it('also applies the same locality fallback during direct imports', function () {
    Storage::fake('local');
    Http::fake([
        'api.mapbox.com/*' => Http::response(['features' => []]),
        'geo.api.gouv.fr/communes*' => Http::response([
            ['code' => '60218', 'nom' => 'Esches', 'codesPostaux' => ['60110'], 'centre' => ['type' => 'Point', 'coordinates' => [2.16, 49.22]]],
        ]),
    ]);
    $lot = app(LotExcelImportService::class)->import(LotTemplateFile::upload(), User::factory()->create()->id);
    $row = $lot->appointments->sole();
    expect($row->address)->toBe('12 RUE DE LARGILIERE')->and($row->ai_warnings)->toBe([])
        ->and($row->status)->toBe(LotAppointment::STATUS_PENDING)
        ->and(LotImportLocation::planningMetadata($row)['location_precision'])->toBe('city');
});

it('does not erase invalid template fields warnings when only the address is edited', function () {
    Http::fake(['api.mapbox.com/*' => Http::response(['features' => [[
        'id' => 'address.1', 'center' => [2.5, 49.5], 'relevance' => 1, 'place_type' => ['address'],
        'text' => 'RUE DE LARGILIERE', 'address' => '12',
        'context' => [['id' => 'postcode.1', 'text' => '60110'], ['id' => 'place.1', 'text' => 'Esches']],
    ]]])]);
    $mapped = app(LotTemplateMapper::class)->normalize(app(LotSpreadsheetExtractor::class)->extract(
        LotTemplateFile::upload([LotTemplateFile::row([7 => 'bad-email', 12 => '123'])]),
    ))['appointments'][0];
    $preview = LotImportPreview::create([
        'uuid' => (string) Str::uuid(), 'status' => LotImportPreview::STATUS_COMPLETED,
        'type' => Lot::TYPE_FULL_CONTROL,
        'original_filename' => 'lot.csv', 'original_file_disk' => 'local', 'original_file_path' => 'unused.csv',
        'created_by' => User::factory()->create()->id, 'payload' => ['appointments' => [$mapped]],
    ]);
    $attributes = ['address' => '12 RUE DE LARGILIERE', 'postal_code' => '60110', 'city' => 'Esches', 'company_name' => 'Beneficiaire SAS'];
    $service = app(LotImportPreviewRowUpdateService::class);
    $service->update($preview, 2, $attributes, $preview->created_by);
    expect($preview->refresh()->payload['appointments'][0]['warnings'])->toHaveCount(2);
    $service->update($preview, 2, [...$attributes, 'customer_email' => 'correct@example.test', 'installer_siren' => '348808007'], $preview->created_by);
    expect($preview->refresh()->payload['appointments'][0]['warnings'])->toBe([]);
});
