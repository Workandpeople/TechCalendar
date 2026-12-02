<?php

use App\Jobs\ProcessLotImportPreviewJob;
use App\Models\ExternalDelegataire;
use App\Models\Lot;
use App\Models\LotImportPreview;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    Storage::fake('local');
    Queue::fake();
    $this->manager = User::factory()->create(['role' => 0, 'admin' => false]);
    $this->actingAs($this->manager);
});

it('keeps the synthesis attached to the preview and transfers only its reference on confirmation', function () {
    $service = Service::create(['name' => 'Fiche test', 'type' => 'COFFRAC', 'average_duration_minutes' => 60]);
    $delegataire = ExternalDelegataire::create(['source' => 'native', 'external_id' => 'SYNTHESIS', 'kind' => 'delegataire',
        'name' => 'Délégataire test', 'is_active' => true]);

    $response = $this->postJson(route('manager.lots.imports.store'), [
        'name' => 'Lot avec synthèse', 'received_at' => '2026-12-02', 'type' => Lot::TYPE_SAMPLE_CONTROL,
        'sampling_percentage' => 20, 'delegataire_id' => $delegataire->id, 'service_id' => $service->id,
        'file' => UploadedFile::fake()->createWithContent('modele.csv', "Nom;Ville\nDossier Import;Paris\n"),
        'synthesis' => UploadedFile::fake()->createWithContent('synthese.csv', "Nom;Ville\nDocument Original;Paris\n"),
    ])->assertAccepted();
    $preview = LotImportPreview::sole();
    expect($preview->synthesis['name'])->toBe('synthese.csv')
        ->and($preview->synthesis['path'])->not->toBe($preview->original_file_path);
    Storage::disk('local')->assertExists([$preview->synthesis['path'], $preview->original_file_path]);
    Queue::assertPushed(ProcessLotImportPreviewJob::class);

    $preview->update(['status' => LotImportPreview::STATUS_COMPLETED, 'total_rows' => 1,
        'payload' => ['appointments' => [['row_number' => 2, 'customer_name' => 'Dossier Import', 'address' => '12 rue Test',
            'postal_code' => '75012', 'city' => 'Paris', 'department_code' => '75', 'latitude' => 48.8, 'longitude' => 2.4]]]]);
    $this->postJson($response->json('confirm_url'), ['selected_rows' => [2]])->assertOk();
    $lot = Lot::sole();
    expect($lot->original_filename)->toBe('modele.csv')->and($lot->synthesis['name'])->toBe('synthese.csv')
        ->and($preview->fresh()->synthesis)->toBeNull()->and($lot->appointments->sole()->customer_name)->toBe('Dossier Import');
    $this->get(route('manager.lots.synthesis.show', $lot))->assertOk()->assertSee('Document Original')->assertDontSee('Dossier Import');
});

function fakeLotSynthesisWorkbook(): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'synthesis-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>');
    $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Clients" r:id="rId1"/><sheet name="Totaux" r:id="rId2"/><sheet name="Masquée" r:id="rId3" state="hidden"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Target="/xl/worksheets/sheet2.xml"/><Relationship Id="rId3" Target="worksheets/sheet3.xml"/></Relationships>');
    $zip->addFromString('xl/sharedStrings.xml', '<sst><si><t>&lt;script&gt;test&lt;/script&gt;</t></si></sst>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet><sheetData><row><c r="A1" t="s"><v>0</v></c><c r="AG1" t="inlineStr"><is><t>HORS APERÇU</t></is></c></row></sheetData></worksheet>');
    $zip->addFromString('xl/worksheets/sheet2.xml', '<worksheet><sheetData><row><c r="C1" t="inlineStr"><is><t>DEUXIÈME FEUILLE</t></is></c></row></sheetData></worksheet>');
    $zip->close();
    try {
        return UploadedFile::fake()->createWithContent('classeur.xlsx', file_get_contents($path));
    } finally {
        unlink($path);
    }
}

it('adds and replaces the private synthesis of an existing lot and renders a bounded, escaped Excel preview', function () {
    $lot = Lot::create(['name' => 'Lot historique', 'type' => Lot::TYPE_SAMPLE_CONTROL, 'created_by' => $this->manager->id]);
    $page = route('manager.lots.synthesis.show', $lot);
    $upload = route('manager.lots.synthesis.store', $lot);
    $download = route('manager.lots.synthesis.download', $lot);
    $this->get(route('manager.lots'))->assertOk()->assertSee('Ajouter une synthèse');
    $this->get(route('manager.lots.show', $lot))->assertOk()->assertSee('Aucune synthèse jointe');
    $this->get($download)->assertNotFound();
    $excel = fakeLotSynthesisWorkbook();
    $this->from($page)->post($upload, [
        'synthesis' => new UploadedFile($excel->getPathname(), 'classeur.xlsx', null, UPLOAD_ERR_OK, true),
    ])->assertSessionHasNoErrors()->assertRedirect($page);
    $path = $lot->fresh()->synthesis['path'];
    $this->get($page)->assertOk()->assertSee('Clients')->assertSee('Totaux')->assertSee('&lt;script&gt;test&lt;/script&gt;', false)
        ->assertDontSee('<script>test</script>', false)->assertDontSee('HORS APERÇU')->assertDontSee('Masquée');
    $this->get($page.'?sheet=1')->assertOk()->assertSee('DEUXIÈME FEUILLE');
    $this->get($download.'?inline=1')->assertDownload('classeur.xlsx')
        ->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get(route('manager.lots'))->assertOk()->assertSee('Consulter la synthèse');

    $this->actingAs(User::factory()->create(['role' => 1, 'admin' => false]));
    $this->get($page)->assertForbidden();
    $this->get($download)->assertForbidden();
    $this->post($upload)->assertForbidden();
    $fakePdf = UploadedFile::fake()->createWithContent('faux.pdf', '<html>pas un PDF</html>');
    $this->actingAs($this->manager)->from($page)->post($upload, [
        'synthesis' => new UploadedFile($fakePdf->getPathname(), 'faux.pdf', 'application/pdf', UPLOAD_ERR_OK, true),
    ])->assertSessionHasErrors('synthesis');
    Storage::disk('local')->assertExists($path);
    $this->post($upload, ['synthesis' => UploadedFile::fake()->createWithContent('nouvelle.csv', "A;B\nRemplacement;2\n")])
        ->assertSessionHasNoErrors()->assertRedirect($page);
    Storage::disk('local')->assertMissing($path);
    $this->get($page)->assertOk()->assertSee('Remplacement');
    $new = $lot->fresh()->synthesis['path'];
    $this->delete(route('manager.lots.destroy', $lot))->assertRedirect(route('manager.lots'));
    Storage::disk('local')->assertMissing($new);
    Queue::assertNothingPushed();
});
