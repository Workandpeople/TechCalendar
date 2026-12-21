<?php

use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\LotImportPreview;
use App\Models\Service;
use App\Models\User;
use App\Services\LotImportConfirmationService;
use App\Services\LotServiceVariants;
use App\Services\LotSpreadsheetExtractor;
use App\Services\LotTemplateMapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\LotTemplateFile;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    $this->actor = User::factory()->create(['role' => 0]);
    $this->actingAs($this->actor);
    $this->first = Service::create(['name' => 'BAR-TH-171 (2025)', 'type' => Service::TYPE_COFFRAC,
        'average_duration_minutes' => 45, 'valid_until' => '2025-12-31']);
    $this->second = Service::create(['name' => 'BAR TH 171 (2026)', 'type' => Service::TYPE_COFFRAC,
        'average_duration_minutes' => 60, 'valid_from' => '2026-01-01']);
});

it('confirms intermediate files without reloading the lot and keeps the selected audience', function () {
    Illuminate\Support\Facades\Storage::fake('local');
    $lot = Lot::create(['name' => 'Lot documents', 'type' => Lot::TYPE_FULL_CONTROL, 'created_by' => $this->actor->id]);
    $row = $lot->appointments()->create(['customer_name' => 'Client', 'status' => LotAppointment::STATUS_PENDING]);
    $this->postJson(route('manager.lots.appointments.documents.store', $row), [
        'document' => Illuminate\Http\UploadedFile::fake()->create('exemple.pdf', 2, 'application/pdf'),
        'batch_intermediate' => '1', 'name' => 'NDD', 'audience' => 'client',
    ])->assertCreated()->assertJsonMissingPath('appointment')->assertJsonPath('lot_appointment_id', $row->id)
        ->assertJsonPath('document.name', 'NDD')->assertJsonPath('document.audience', 'client');
    expect($row->documents()->sole()->delegataire_visible)->toBeFalse();
});

it('applies inclusive periods to each row and preserves the chosen sheet when there is no date', function () {
    $file = LotTemplateFile::upload([
        LotTemplateFile::row([14 => '31/12/2025']),
        LotTemplateFile::row([0 => 'DOS-2', 14 => '46023']),
        LotTemplateFile::row([0 => 'DOS-3', 14 => '']),
    ]);
    $payload = app(LotTemplateMapper::class)->normalize(app(LotSpreadsheetExtractor::class)->extract($file));
    $preview = LotImportPreview::create(['uuid' => (string) Str::uuid(), 'name' => 'Lot mixte',
        'type' => Lot::TYPE_FULL_CONTROL, 'service_id' => $this->first->id, 'created_by' => $this->actor->id,
        'status' => LotImportPreview::STATUS_COMPLETED, 'payload' => $payload, 'normalized_rows' => 3,
        'original_filename' => 'modele.csv', 'original_file_disk' => 'local', 'original_file_path' => 'modele.csv']);
    $lot = app(LotImportConfirmationService::class)->confirm($preview, [2, 3, 4]);
    $rows = $lot->appointments()->orderBy('row_number')->get();
    expect($rows->pluck('engagement_date')->all())->toBe(['2025-12-31', '2026-01-01', null])
        ->and($rows->pluck('service_id')->all())->toBe([$this->first->id, $this->second->id, $this->first->id])
        ->and($rows->pluck('duration_minutes')->all())->toBe([45, 60, 45]);
});

it('keeps variants within the selected phase and recognises agricultural sheets', function () {
    $create = fn ($name) => Service::create(['name' => $name, 'type' => Service::TYPE_COFFRAC,
        'average_duration_minutes' => 60, 'valid_from' => '2026-01-01']);
    $first = $create('BAR TH 177 P1');
    $create('BAR-TH-177_P2');
    $create('SAV BAR TH 177 P1');
    $row = ['row_number' => 2, 'engagement_date' => '2026-01-01'];
    expect((new LotServiceVariants($first))->forRow($row)->id)->toBe($first->id);
    $old = $create('AGRI TH 117 (2025)');
    $old->update(['valid_from' => null, 'valid_until' => '2025-12-31']);
    $new = $create('AGRI-TH-117 (2026)');
    expect((new LotServiceVariants($old))->forRow($row)->id)->toBe($new->id);
});

it('rejects invalid dates, gaps and overlapping dates instead of guessing', function () {
    $file = LotTemplateFile::upload([LotTemplateFile::row([14 => '31/02/2026'])]);
    expect(fn () => app(LotTemplateMapper::class)->normalize(app(LotSpreadsheetExtractor::class)->extract($file)))
        ->toThrow(RuntimeException::class, 'Ligne 2, colonne O');
    $row = ['row_number' => 2, 'engagement_date' => '2026-01-01'];
    $this->second->update(['valid_from' => '2026-01-02']);
    expect(fn () => (new LotServiceVariants($this->first))->forRow($row))->toThrow(RuntimeException::class, 'aucune fiche valable');
    $this->first->update(['valid_until' => '2026-01-15']);
    $this->second->update(['valid_from' => '2026-01-01']);
    expect(fn () => (new LotServiceVariants($this->first))->forRow($row))->toThrow(RuntimeException::class, 'plusieurs variantes');
});

it('downloads a styled blank template that imports rows with and without an engagement date', function () {
    $content = $this->get(route('manager.lots.template'))->assertOk()->assertDownload('modele-lot.xlsx')->streamedContent();
    $file = Illuminate\Http\UploadedFile::fake()->createWithContent('modele.xlsx', $content);
    $extractor = app(LotSpreadsheetExtractor::class);
    expect($extractor->extract($file))->toBeEmpty();

    $zip = new ZipArchive;
    expect($zip->open($file->path()))->toBeTrue();
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    expect($sheet)->toContain('A1:O1', LotTemplateMapper::ENGAGEMENT_HEADER);
    expect($zip->getFromName('xl/styles.xml'))->toContain('FFFEC309', 'FFFB0007', 'dd/mm/yyyy');

    $xml = simplexml_load_string($sheet);
    $xml->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    foreach (['A2' => '101', 'A3' => '102', 'O2' => '46023'] as $cell => $value) {
        $xml->xpath("//x:c[@r='$cell']")[0]->addChild('v', $value);
    }
    $zip->addFromString('xl/worksheets/sheet1.xml', $xml->asXML());
    $zip->close();

    $mapped = app(LotTemplateMapper::class)->normalize($extractor->extract($file));
    expect(array_column($mapped['appointments'], 'engagement_date'))->toBe(['2026-01-01', null]);
});

it('counts distinct lots or individual matching rows and defaults to ongoing lots', function () {
    foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
        $lot = Lot::create(['name' => 'Lot '.$name, 'type' => Lot::TYPE_FULL_CONTROL, 'created_by' => $this->actor->id,
            'delegataire' => $name, 'service_id' => $this->first->id, 'status' => $name === 'Gamma' ? Lot::STATUS_ARCHIVED : Lot::STATUS_IN_PROGRESS]);
        foreach ([$this->first, $this->second] as $sheet) {
            $lot->appointments()->create(['customer_name' => 'Client '.$name, 'service_id' => $sheet->id, 'status' => LotAppointment::STATUS_PENDING]);
        }
    }
    $this->get(route('manager.lots'))->assertOk()->assertViewHas('lots', fn ($lots) => $lots->total() === 2)
        ->assertSee('Alpha (1)')->assertSee('En cours (2)')->assertSee('Complet archivé (1)');
    $this->get(route('manager.lots', ['view' => 'list', 'sheets' => [$this->first->id, $this->second->id], 'delegates' => ['name:Beta']]))
        ->assertOk()->assertViewHas('lots', fn ($lots) => $lots->total() === 1)->assertSee('Beta (1)');
    $this->get(route('manager.lots', ['view' => 'dossiers', 'status' => 'all', 'sheets' => [$this->second->id]]))
        ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 3)->assertSee('Gamma (1)');
});
