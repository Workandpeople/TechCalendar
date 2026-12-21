<?php

use App\Models\Dossier;
use App\Models\User;
use App\Services\Crm\DossierSpreadsheetAttachment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    Storage::fake('local');
    Http::preventStrayRequests();
    Mail::fake();
    Queue::fake();
    $this->actingAs(User::factory()->create(['role' => 0, 'admin' => false]));
    $this->dossier = Dossier::create(['reference' => 'EXCEL-TEST', 'last_name' => 'DEMO', 'first_name' => 'Alex',
        'address' => 'Rue de test', 'city' => 'Paris']);
    $this->url = route('v2.dossiers.documents.store', $this->dossier);
});

afterEach(function () {
    Http::assertNothingSent();
    Mail::assertNothingOutgoing();
    Queue::assertNothingPushed();
});

it('stores and downloads workbooks with their original format without changing the dossier workflow', function (string $extension, ?string $detectedMime) {
    $operation = $this->dossier->operations()->create();
    $operation->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
    $path = __DIR__.'/../Fixtures/documents/workbook.'.$extension;
    $content = file_get_contents($path);
    $file = $detectedMime === null
        ? new UploadedFile($path, 'tableau.'.strtoupper($extension), test: true)
        : UploadedFile::fake()->createWithContent('tableau.'.$extension, $content)->mimeType($detectedMime);

    $this->post($this->url, ['name' => 'Tableau', 'document' => $file, 'audience' => 'internal'])
        ->assertRedirect()->assertSessionHasNoErrors();

    $document = $this->dossier->documents()->sole();
    expect($document->mime_type)->toBe(DossierSpreadsheetAttachment::from($extension)->mime())
        ->and($document->path)->toEndWith('.'.$extension)
        ->and($document->document_type)->toBe('free')
        ->and($document->client_visible)->toBeFalse()
        ->and($document->delegataire_visible)->toBeFalse()
        ->and($operation->fresh()->legacy_status)->toBe('RDV ATTENTE VISITE')
        ->and(Storage::disk('local')->get($document->path))->toBe($content);
    $this->get(route('v2.documents.download', [$document, 'preview' => 1]))
        ->assertOk()->assertDownload('Tableau - Alex DEMO.'.$extension)->assertHeaderMissing('X-TC-Document-Preview');
})->with([
    'legacy Excel' => ['xls', null],
    'modern Excel' => ['xlsx', null],
    'modern Excel detected as ZIP' => ['xlsx', 'application/zip'],
]);

it('rejects a non-workbook ZIP renamed to xlsx before creating a document', function () {
    $temporary = tmpfile();
    $path = stream_get_meta_data($temporary)['uri'];
    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::OVERWRITE))->toBeTrue();
    $zip->addFromString('notes.txt', 'Un fichier sans classeur');
    $zip->close();
    try {
        $file = new UploadedFile($path, 'tableau.xlsx', test: true);
        $this->postJson($this->url, ['name' => 'Tableau', 'document' => $file])
            ->assertUnprocessable()->assertJsonPath('errors.document.0', DossierSpreadsheetAttachment::INVALID);
    } finally {
        fclose($temporary);
    }

    expect($this->dossier->documents()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('rejects a text file renamed to Excel even with a client Excel MIME', function () {
    $temporary = tmpfile();
    fwrite($temporary, 'Ce texte ne contient aucun classeur.');
    $file = new UploadedFile(stream_get_meta_data($temporary)['uri'], 'tableau.xls', 'application/vnd.ms-excel', test: true);

    $this->postJson($this->url, ['name' => 'Tableau', 'document' => $file])
        ->assertUnprocessable()->assertJsonPath('errors.document.0', DossierSpreadsheetAttachment::INVALID);
    expect($this->dossier->documents()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('keeps PDF mandatory for reports and explains how to upload a spreadsheet instead', function (string $extension) {
    $file = new UploadedFile(__DIR__.'/../Fixtures/documents/workbook.'.$extension, 'tableau.'.$extension, test: true);
    $this->postJson($this->url, [
        'document_type' => 'report', 'document' => $file, 'version' => $this->dossier->version,
        'control_reference' => 'TEST', 'inspected_on' => now()->toDateString(),
        'issued_on' => now()->toDateString(), 'outcome' => 'satisfactory',
    ])->assertUnprocessable()->assertJsonValidationErrors('document')
        ->assertJsonPath('errors.document.0', 'Le rapport de contrôle doit être un PDF. Pour ajouter un classeur Excel, choisis « Document libre ».');

    expect($this->dossier->documents()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
})->with(['xls', 'xlsx']);
