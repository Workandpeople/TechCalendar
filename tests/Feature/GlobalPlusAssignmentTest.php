<?php

use App\Jobs\AssignGlobalPlusTechnicianJob;
use App\Jobs\CreateGlobalPlusDemandJob;
use App\Jobs\ExportDossierToGlobalPlus;
use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\ExternalDelegataire;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\Service;
use App\Models\User;
use App\Services\GlobalPlus\DossierGlobalPlus;
use App\Services\GlobalPlus\GlobalPlusApiException;
use App\Services\GlobalPlus\GlobalPlusAppointmentService;
use App\Services\GlobalPlus\GlobalPlusAssignmentPendingException;
use App\Services\GlobalPlus\GlobalPlusClient;
use App\Services\GlobalPlus\InvoicePdfReader;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Monolog\Handler\TestHandler;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    Bus::fake([CreateGlobalPlusDemandJob::class, AssignGlobalPlusTechnicianJob::class]);
    $this->runGlobalPlusJobs = function (): void {
        $operation = data_get($this->row->refresh()->global_plus_payload, 'workflow.id');
        $creation = Bus::dispatched(CreateGlobalPlusDemandJob::class)->first(fn ($job) => $job->operationId === $operation);
        $assignment = Bus::dispatched(AssignGlobalPlusTechnicianJob::class)->first(fn ($job) => $job->operationId === $operation);
        if ($creation) {
            try {
                $creation->handle(app(GlobalPlusAppointmentService::class));
            } catch (Throwable $exception) {
                $creation->failed($exception);

                return;
            }
            $assignment = unserialize($creation->chained[0]);
        }
        if ($assignment) {
            for ($attempt = 1; $attempt <= $assignment->tries; $attempt++) {
                try {
                    $assignment->handle(app(GlobalPlusAppointmentService::class));
                    break;
                } catch (Throwable $exception) {
                    if ($attempt === $assignment->tries) {
                        $assignment->failed($exception);
                    }
                }
            }
        }
    };
    $this->submitAndRun = function (string $routeName, array $payload) {
        $response = $this->postJson(route($routeName, $this->row), $payload);
        if (! $response->isSuccessful()) {
            return $response;
        }
        $response->assertAccepted();
        ($this->runGlobalPlusJobs)();

        return $this->getJson(route('manager.lots.appointments.global-plus.status', $this->row));
    };
    Http::preventStrayRequests();
    config(['services.global_plus.api_url' => 'https://global-plus.test', 'services.global_plus.api_key' => 'fake', 'services.global_plus.bureau_id' => 1035]);
    $actor = User::factory()->create(['role' => 0, 'admin' => false]);
    $tech = User::factory()->create(['role' => 2, 'email' => 'tech@example.test']);
    $service = Service::create(['type' => 'BAR EN 101', 'name' => 'BAR EN 101', 'average_duration_minutes' => 90]);
    $appointment = Appointment::create([
        'technician_id' => $tech->id, 'service_id' => $service->id, 'created_by' => $actor->id,
        'customer_first_name' => 'Camille', 'customer_last_name' => 'Martin', 'customer_phone' => '0600000000',
        'address' => '12 Rue Inspection', 'latitude' => 49.5, 'longitude' => 2.5,
        'starts_at' => '2026-10-01 10:00:00', 'ends_at' => '2026-10-01 11:30:00', 'duration_minutes' => 90,
    ]);
    $lot = Lot::create(['name' => 'Lot client', 'delegataire' => 'Delegataire TC', 'type' => Lot::TYPE_FULL_CONTROL, 'created_by' => $actor->id]);
    $this->row = LotAppointment::create([
        'lot_id' => $lot->id, 'appointment_id' => $appointment->id, 'service_id' => $service->id,
        'status' => LotAppointment::STATUS_PLACED, 'processing_mode' => LotAppointment::PROCESSING_MODE_PHYSICAL,
        'internal_reference' => 'ALVEA-ACT-1616542/OP-2261616', 'external_reference' => '16013', 'source' => 'coffrac',
        'customer_name' => 'Beneficiaire SAS', 'company_name' => 'Beneficiaire SAS',
        'customer_first_name' => 'Camille', 'customer_last_name' => 'Martin', 'customer_email' => 'client@example.test',
        'address' => '12 Rue Inspection', 'postal_code' => '60110', 'city' => 'Esches',
        'beneficiary_address' => '10 Rue Siege', 'beneficiary_postal_code' => '75002', 'beneficiary_city' => 'Paris',
        'installer_siren' => '348808007', 'installer_name' => 'Nouveau nom installateur',
    ]);
    $this->payload = ['client_address_id' => 700, 'client_delegataire_confirmed' => true, 'installer_address_id' => 901, 'controller_id' => 2198, 'version_formulaire_id' => 3310, 'send_documents' => false];
    $this->remote = ['id' => 8123, 'idDemande' => 5637, 'idControleur' => 2198, 'dateIntervention' => '2026-10-01T10:00:00', 'dateInterventionEnd' => '2026-10-01T11:30:00'];
    $this->interventionList = 'default';
    $this->interventionListStatus = 200;
    $this->verificationForbidden = false;
    $this->remoteReadCount = 0;
    $this->globalPlusLogs = new TestHandler;
    Log::channel('global_plus')->getLogger()->pushHandler($this->globalPlusLogs);
    $this->clients = [['clientId' => 1234, 'adresseClient' => ['id' => 700, 'raisonSociale' => 'Delegataire Global', 'adresse' => '1 Rue Delegataire']]];
    $this->versions = [['versionFormulaireId' => 3310, 'id' => 31, 'libelle' => 'BAR EN 101', 'actif' => true]];
    $this->forbiddenPath = null;
    $this->demandResponse = Http::response('"5637"');
    $this->demandDetails = Http::response(['id' => 5637]);
    Http::fake(fn ($request) => $this->forbiddenPath !== null && str_ends_with($request->url(), $this->forbiddenPath) ? Http::response('', 403) : match ($request->url()) {
        'https://global-plus.test/api/Auth/token' => Http::response(['token' => 'fake-token']),
        'https://global-plus.test/api/Client/Liste' => Http::response($this->clients),
        'https://global-plus.test/api/Entreprise/Liste' => Http::response([['idEntreprise' => 42, 'adresseEntreprise' => ['id' => 901, 'raisonSociale' => 'Ancien nom installateur', 'siren' => '348 808 007']]]),
        'https://global-plus.test/api/Auth/Controllers' => Http::response([['id' => 2198, 'email' => 'tech@example.test', 'etat' => true]]),
        'https://global-plus.test/api/VersionFormulaire/GetVersionFormulaires/true' => Http::response($this->versions),
        'https://global-plus.test/api/Demande' => $this->demandResponse,
        'https://global-plus.test/api/Demande/5637' => $this->demandDetails,
        'https://global-plus.test/api/Intervention/ByDemande/5637' => $this->verificationForbidden && ++$this->remoteReadCount > 1 ? Http::response([], 403) : Http::response($this->interventionList === 'default' ? [$this->remote] : $this->interventionList, $this->interventionListStatus),
        'https://global-plus.test/api/Intervention/Patch/8123' => Http::response(null, 204),
        'https://global-plus.test/api/Demande/changeDemandFiles/5637' => Http::response(['result' => true]),
        default => throw new RuntimeException('Unexpected request: '.$request->url()),
    });
    $this->actingAs($actor);
});

it('exports a recorded phone contact to the unique configured controller and never books a physical visit', function () {
    config(['services.global_plus.contact_controller_email' => 'Tech@Example.Test']);
    $this->travelTo(now()->setDate(2026, 10, 1)->setTime(10, 0));
    $this->row->lot->update(['type' => Lot::TYPE_FULL_CONTACT_CONTROL]);
    $this->row->update(['appointment_id' => null, 'status' => LotAppointment::STATUS_PENDING, 'processing_mode' => null, 'duration_minutes' => 90]);
    $this->postJson(route('planner.book.lots.appointments.contact', $this->row), [
        'contact_satisfaction' => true, 'contact_comment' => 'Contact terminé',
    ])->assertOk()->assertJsonPath('global_plus.is_contact', true)->assertJsonPath('global_plus.can_create_global_plus', true);
    Http::assertNothingSent();
    $this->getJson(route('planner.book.lots.appointments.global-plus.references', $this->row))->assertOk()
        ->assertJsonPath('suggested_controller_id', 2198)->assertJsonCount(1, 'controllers');
    ($this->submitAndRun)('planner.book.lots.appointments.global-plus.store', ['controller_id' => 999] + $this->payload)->assertOk();
    Http::assertSent(fn ($request) => $request->method() === 'PATCH' && $request->data()[0]['value'] === 2198
        && $request->data()[1]['value'] === '2026-10-01T10:00:00' && $request->data()[2]['value'] === '2026-10-01T11:30:00');
    expect($this->row->fresh()->appointment_id)->toBeNull();
    $this->postJson(route('planner.book.lots.appointments.global-plus.store', $this->row), $this->payload)->assertStatus(422);
});

it('blocks phone exports when the configured controller is unavailable', function () {
    config(['services.global_plus.contact_controller_email' => 'absent@example.test']);
    $this->row->update(['appointment_id' => null, 'status' => LotAppointment::STATUS_CONTACT_PROCESSED,
        'processing_mode' => LotAppointment::PROCESSING_MODE_CONTACT, 'contact_processed_at' => now()]);
    $this->postJson(route('planner.book.lots.appointments.global-plus.store', $this->row), $this->payload)->assertStatus(422);
    expect($this->row->fresh()->global_plus_status)->toBeNull();
});

afterEach(function () {
    Http::assertNotSent(fn ($request) => $request->method() === 'GET'
        && (str_contains($request->url(), 'ListInterventions') || preg_match('#/api/Intervention/\d+(?:$|\?)#', $request->url())));
});

it('queues a native CRM export without creating a lot and reads the public dossier number privately', function (bool $demandReadable, ?string $legacyReference, ?string $lotName) {
    config(['crm.v2_enabled' => true]);
    Bus::fake([ExportDossierToGlobalPlus::class]);
    $appointment = $this->row->appointment;
    $dossier = Dossier::create(['reference' => 'DOS-01M9DF0JF1FDSNFQTYBBZQCRZ0', 'first_name' => 'Camille', 'last_name' => 'Martin',
        'address' => '12 Rue Inspection', 'postal_code' => '60110', 'city' => 'Esches']);
    $dossier->forceFill(['legacy_reference' => $legacyReference, 'legacy_lot_name' => $lotName])->save();
    $expectedReference = $legacyReference ?? '';
    $operation = $dossier->operations()->create(['service_id' => $appointment->service_id]);
    $appointment->forceFill(['dossier_operation_id' => $operation->id, 'status' => Appointment::STATUS_SCHEDULED])->save();
    $this->row->update(['appointment_id' => null]);
    $this->demandDetails = $demandReadable
        ? Http::response(['id' => 5637, 'numero' => '1035-00017', 'interventions' => [['id' => 8123, 'number' => '1035-00042']]])
        : Http::response([], 403);
    if (! $demandReadable) {
        $this->remote['numeroIntervention'] = '1035-00017';
    }
    $route = fn (string $action) => route('v2.dossiers.global-plus.'.$action, [$dossier, $operation]);
    $this->get(route('v2.dossiers.show', $dossier))->assertOk()->assertSee('data-dossier-global-plus', false)
        ->assertSee('data-global-plus-title class="gc-input" readonly', false);
    $this->getJson($route('references'))->assertOk()->assertJsonPath('suggested_controller_id', 2198)
        ->assertJsonPath('default_title', 'Référence Interne')->assertJsonPath('default_sub_title', $expectedReference);
    $this->postJson($route('store'), $this->payload + ['title' => 'Ancien titre', 'sub_title' => 'Ancien sous-titre'])
        ->assertAccepted()->assertJsonPath('status', 'creation_pending');
    $this->postJson($route('store'), $this->payload)->assertUnprocessable();
    $job = Bus::dispatched(ExportDossierToGlobalPlus::class)->sole();
    $job->handle(app(DossierGlobalPlus::class));
    $job->handle(app(DossierGlobalPlus::class));
    $this->getJson($route('show'))->assertOk()->assertJsonPath('status', 'created')->assertJsonPath('reference', '1035-00017');
    $comment = $dossier->comments()->sole();
    expect($comment->body)->toContain('1035-00017')->and($comment->client_visible)->toBeFalse()
        ->and($comment->delegataire_visible)->toBeFalse()->and(Lot::count())->toBe(1)->and(LotAppointment::count())->toBe(1);
    expect(Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/Demande')))->toHaveCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/Demande')
        && $request['title'] === 'Référence Interne' && $request['subTitle'] === $expectedReference
        && ! array_key_exists('externalReference', $request->data()));
    [$patch] = Http::recorded(fn ($request) => $request->method() === 'PATCH')->sole();
    expect($patch->header('Content-Type'))->toBe(['application/json-patch+json'])
        ->and(array_slice($patch->data(), 3))->toBe($lotName === null ? [] : [
            ['op' => 'replace', 'path' => '/ExternalReference', 'value' => $lotName],
        ]);
    expect(Http::recorded(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/Demande/5637')))->toHaveCount(1);
})->with([[true, null, null], [false, 'DOS00061648-c', 'LOT 327']]);

it('keeps the business reference separate when editing or linking an existing CRM dossier to a lot', function () {
    config(['crm.v2_enabled' => true]);
    $dossier = Dossier::create(['reference' => 'DOS-01M9DF0JF1FDSNFQTYBBZQCRZ0', 'last_name' => 'Martin',
        'address' => '12 Rue Inspection', 'postal_code' => '60110', 'city' => 'Esches']);
    $operation = $dossier->operations()->create(['service_id' => $this->row->service_id]);
    $this->row->appointment->forceFill(['dossier_operation_id' => $operation->id])->save();
    $this->row->forceFill(['dossier_operation_id' => $operation->id, 'source' => LotAppointment::SOURCE_CRM_LINK,
        'internal_reference' => $dossier->reference])->save();
    $refs = route('v2.dossiers.global-plus.references', [$dossier, $operation]);
    $this->getJson($refs)->assertOk()->assertJsonPath('default_sub_title', '');

    $data = ['version' => $dossier->fresh()->version, 'last_name' => 'Martin', 'address' => $dossier->address, 'city' => $dossier->city];
    $this->putJson(route('v2.dossiers.update', $dossier), [...$data, 'legacy_reference' => $dossier->reference])
        ->assertUnprocessable()->assertJsonValidationErrors('legacy_reference');
    $this->put(route('v2.dossiers.update', $dossier), [...$data, 'legacy_reference' => 'DOS00061648-c'])->assertSessionHasNoErrors();
    expect($dossier->fresh()->reference)->toBe($dossier->reference);
    $this->getJson($refs)->assertOk()->assertJsonPath('default_title', 'Référence Interne')->assertJsonPath('default_sub_title', 'DOS00061648-c');
    $this->getJson(route('manager.lots.appointments.global-plus.references', $this->row))->assertOk()
        ->assertJsonPath('default_sub_title', 'DOS00061648-c');
    $payload = app(GlobalPlusAppointmentService::class)->demandPayload($this->row->fresh(), $this->payload + ['sub_title' => 'WRONG']);
    expect($payload['subTitle'])->toBe('DOS00061648-c');
    Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/Demande'));
});

it('records the public number on a placed lot even when ByDemande has only technical fields', function () {
    config(['crm.v2_enabled' => true]);
    $dossier = Dossier::create(['reference' => 'LOT-GLOBAL-NUMERO', 'last_name' => 'Exemple', 'address' => 'Rue Test', 'city' => 'Paris']);
    $operation = $dossier->operations()->create(['service_id' => $this->row->service_id]);
    $this->row->appointment->forceFill(['dossier_operation_id' => $operation->id])->save();
    $this->interventionList = [['id' => 8123, 'idTypeIntervention' => 3310, 'etat' => 'En cours', 'externalReference' => null]];
    $this->demandDetails = Http::response(['id' => 5637, 'numero' => '1035-00017']);

    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'appointment_sent');
    $comment = $dossier->comments()->sole();
    expect($comment->body)->toContain('1035-00017')->and($comment->client_visible)->toBeFalse()->and($comment->delegataire_visible)->toBeFalse();
    Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/Demande/5637'));
});

it('recovers the public number for an existing dossier without recreating or reassigning it', function (bool $fromLot) {
    config(['crm.v2_enabled' => true]);
    $dossier = Dossier::create(['reference' => 'RECUP-NUMERO', 'last_name' => 'Exemple', 'address' => 'Rue Test', 'city' => 'Paris']);
    $operation = $dossier->operations()->create(['service_id' => $this->row->service_id]);
    if ($fromLot) {
        $this->row->forceFill(['dossier_operation_id' => $operation->id, 'global_plus_demand_id' => '5637',
            'global_plus_intervention_id' => '8123', 'global_plus_status' => 'appointment_sent'])->save();
    } else {
        $operation->forceFill(['global_plus_export' => ['demand_id' => '5637', 'intervention_id' => '8123', 'status' => 'created']])->save();
    }

    $route = route('v2.dossiers.global-plus.reference.recover', [$dossier, $operation]);
    $this->demandDetails = Http::response(['id' => 5637, 'numero' => '1035-00099', 'interventions' => [['id' => 8124, 'idDemande' => 5637]]]);
    $this->postJson($route)->assertUnprocessable();
    expect($dossier->comments()->count())->toBe(0);

    $this->demandDetails = Http::response(['id' => 5637, 'numero' => '1035-00017', 'interventions' => [['id' => 8123, 'idDemande' => 5637]]]);
    $this->postJson($route)->assertOk()->assertJsonPath('reference', '1035-00017');
    $this->postJson($route)->assertOk()->assertJsonPath('reference', '1035-00017');
    $comment = $dossier->comments()->sole();
    expect($comment->client_visible)->toBeFalse()->and($comment->delegataire_visible)->toBeFalse();
    Http::assertNotSent(fn ($request) => ! ($request->method() === 'GET' || str_ends_with($request->url(), '/Auth/token')));
    expect(Http::recorded(fn ($request) => $request->method() === 'GET'))->toHaveCount(2);
})->with([false, true]);

it('confirms a failed lot export as manually added without any new source writes', function () {
    $this->row->update(['global_plus_status' => 'creation_uncertain', 'global_plus_error_message' => 'Réponse incertaine']);
    $this->patchJson(route('manager.lots.appointments.global-plus.update', $this->row), ['mark_added_manually' => true])
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'added_manually')->assertJsonPath('appointment.global_plus_error_message', null);
    $this->postJson(route('manager.lots.appointments.global-plus.store', $this->row), $this->payload)->assertUnprocessable();
    Http::assertNothingSent();
});

it('allows completing a real Global Plus number when the API only returned a technical demand id', function () {
    config(['crm.v2_enabled' => true]);
    $dossier = Dossier::create(['reference' => 'TEST-GLOBAL-NUMERO', 'last_name' => 'Exemple', 'address' => 'Rue Test', 'city' => 'Paris']);
    $operation = $dossier->operations()->create(['service_id' => $this->row->service_id]);
    $operation->forceFill(['global_plus_export' => ['demand_id' => '5637', 'status' => 'created']])->save();
    $route = route('v2.dossiers.global-plus.reference', [$dossier, $operation]);
    $this->postJson($route, ['number' => '5637'])->assertUnprocessable()->assertJsonValidationErrors('number');
    $this->postJson($route, ['number' => '#1035-00017'])->assertOk()->assertJsonPath('reference', '1035-00017');
    $this->postJson($route, ['number' => '1035-00018'])->assertUnprocessable();
    expect($dossier->comments()->sole()->client_visible)->toBeFalse();
    Http::assertNothingSent();
});

it('uses the invoice customer number for a RES-EC-104 preview and queued creation without sending the invoice', function () {
    $this->row->service->update(['name' => 'RES EC 104 (01/01/25)']);
    $dir = 'lot-appointment-documents/'.$this->row->id;
    $this->row->documents()->create(['name' => 'FACTURE - TEST', 'original_name' => 'piece.pdf',
        'disk' => 'local', 'mime' => 'application/pdf', 'path' => $dir.'/piece.pdf', 'size' => 100]);
    $this->mock(InvoicePdfReader::class)->shouldReceive('firstPage')->with($dir, $dir.'/piece.pdf')
        ->andReturn("FACTURE : 2026-7075\nNuméro Client : YNT-2024-9180\nDevis n° 9180");
    foreach (['manager.lots', 'planner.book.lots'] as $prefix) {
        $this->getJson(route($prefix.'.appointments.global-plus.references', $this->row))->assertOk()
            ->assertJsonPath('default_sub_title', 'YNT-2024-9180')->assertJsonPath('default_title', 'Référence Interne')
            ->assertJsonPath('sub_title_hint', fn ($hint) => str_contains($hint, 'lu sur la facture'));
    }
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload + ['sub_title' => 'WRONG'])->assertOk();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/Demande')
        && $request['title'] === 'Référence Interne' && $request['subTitle'] === 'YNT-2024-9180' && ! isset($request['files']));
    expect($this->row->fresh()->internal_reference)->toBe('ALVEA-ACT-1616542/OP-2261616');
});

it('confines the invoice to the selected CRM operation and falls back when ambiguous or unreadable', function () {
    $this->row->service->update(['name' => 'RES-EC-104 LUMINAIRE']);
    $dossier = Dossier::create(['reference' => 'CRM-TEST', 'last_name' => 'Test', 'address' => 'Rue Test', 'city' => 'Paris']);
    $dossier->forceFill(['legacy_reference' => 'EXCEL-008'])->save();
    $operation = $dossier->operations()->create(['service_id' => $this->row->service_id]);
    $other = $dossier->operations()->create(['service_id' => $this->row->service_id]);
    $dir = 'crm/dossiers/'.$dossier->id;
    $create = fn ($id, $file) => $dossier->documents()->create(['name' => 'Facture travaux',
        'document_type' => 'free', 'dossier_operation_id' => $id, 'author_id' => auth()->id(),
        'mime_type' => 'application/pdf', 'path' => $dir.'/'.$file, 'size' => 100]);
    $create($other->id, 'other.pdf');
    $create(null, 'shared.pdf');
    $this->mock(InvoicePdfReader::class)->shouldReceive('firstPage')->twice()
        ->with($dir, $dir.'/chosen.pdf')->andReturn('N° Client : YNT-001', null);
    $subtitle = fn () => app(DossierGlobalPlus::class)->references($operation->fresh(), null)['default_sub_title'];
    expect($subtitle())->toBe('EXCEL-008');
    $create($operation->id, 'chosen.pdf');
    expect($subtitle())->toBe('YNT-001')->and($subtitle())->toBe('EXCEL-008');
    $create($operation->id, 'other-version.pdf');
    expect($subtitle())->toBe('EXCEL-008');
});

it('does not open invoices on unrelated services or other dated variants', function (string $name) {
    $this->row->service->update(['name' => $name]);
    $this->row->documents()->create(['name' => 'Facture', 'original_name' => 'invoice.pdf',
        'disk' => 'local', 'mime' => 'application/pdf', 'path' => 'invoice.pdf', 'size' => 100]);
    $this->mock(InvoicePdfReader::class)->shouldNotReceive('firstPage');
    $refs = app(GlobalPlusAppointmentService::class)->referenceDataFor($this->row);
    expect($refs['default_sub_title'])->toBe($this->row->internal_reference)->and($refs['sub_title_hint'])->toBeNull();
})->with(['BAR-EN-101', 'RES-EC-1040', 'SAV RES-EC-104', 'RES EC 104 (01/01/24)']);

it('reads a real local PDF without accepting a foreign path, invalid file or missing executable', function () {
    $disk = Storage::fake('local');
    $dir = 'crm/dossiers/12';
    $reader = app(InvoicePdfReader::class);
    $disk->put($dir.'/invalid.pdf', 'Not a PDF');
    expect($reader->firstPage($dir, $dir.'/invalid.pdf'))->toBeNull()
        ->and($reader->firstPage($dir, 'crm/dossiers/13/document.pdf'))->toBeNull();
    if (! is_executable(config('services.global_plus.pdftotext'))) {
        $this->markTestSkipped('Poppler not installed');
    }
    $stream = 'BT /F1 14 Tf 10 100 Td (Numero Client : YNT-2024-9180) Tj ET';
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream",
    ];
    $pdf = "%PDF-1.4\n";
    $xref = "xref\n0 6\n0000000000 65535 f \n";
    foreach ($objects as $i => $object) {
        $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= ($i + 1)." 0 obj\n".$object."\nendobj\n";
    }
    $pdf .= $xref."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
    $disk->put($dir.'/test.pdf', $pdf);
    expect($reader->firstPage($dir, $dir.'/test.pdf'))->toContain('YNT-2024-9180');
    config(['services.global_plus.pdftotext' => '/missing/binary']);
    expect($reader->firstPage($dir, $dir.'/test.pdf'))->toBeNull();
});

it('matches by SIREN and sends beneficiary, inspection, client and reference to their distinct destinations', function () {
    $service = app(GlobalPlusAppointmentService::class);
    expect($service->referenceDataFor($this->row)['suggested_installer_address_id'])->toBe(901);
    $this->getJson(route('manager.lots.appointments.global-plus.references', $this->row))->assertOk()
        ->assertJsonPath('default_title', 'Référence Interne')->assertJsonPath('default_sub_title', 'ALVEA-ACT-1616542/OP-2261616');
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload + ['title' => $this->row->internal_reference, 'sub_title' => 'Lot client'])
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'created');
    Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->url() === 'https://global-plus.test/api/Demande'
        && $request['title'] === 'Référence Interne'
        && $request['subTitle'] === 'ALVEA-ACT-1616542/OP-2261616'
        && ! array_key_exists('externalReference', $request->data())
        && $request['client']['id'] === 700 && $request['client']['raisonSociale'] === 'Delegataire Global'
        && $request['lieuInspection']['adresse'] === '12 Rue Inspection'
        && $request['lieuInspection']['codePostal'] === '60110'
        && $request['lieuInspection']['nom'] === 'Martin'
        && $request['lieuInspection']['raisonSociale'] === 'Martin'
        && ! array_key_exists('prenom', $request['lieuInspection'])
        && $request['beneficiaire']['adresse'] === '10 Rue Siege'
        && $request['beneficiaire']['codePostal'] === '75002'
        && $request['beneficiaire']['prenom'] === 'Camille' && $request['beneficiaire']['nom'] === 'Beneficiaire SAS'
        && $request['beneficiaire']['email'] === 'client@example.test'
        && collect(['client', 'lieuInspection', 'beneficiaire', 'entreprise'])->every(fn ($field) => $request[$field]['civilite'] === 'M.')
    );
    Http::assertSent(fn ($request) => $request->method() === 'PATCH'
        && $request->url() === 'https://global-plus.test/api/Intervention/Patch/8123'
        && $request->data()[0] === ['op' => 'replace', 'path' => '/idControleur', 'value' => 2198]);
    expect($this->row->refresh()->global_plus_intervention_id)->toBe('8123');
});

it('uses the current lot name only on the resolved intervention, limited to 100 characters', function () {
    $this->postJson(route('manager.lots.appointments.global-plus.store', $this->row),
        $this->payload + ['externalReference' => 'Wrong lot'])->assertAccepted();
    $name = 'LOT '.str_repeat('É', 96);
    $this->row->lot->update(['name' => '  '.$name.' suite']);
    ($this->runGlobalPlusJobs)();

    [$patch] = Http::recorded(fn ($request) => $request->method() === 'PATCH')->sole();
    expect($patch->url())->toBe('https://global-plus.test/api/Intervention/Patch/8123')
        ->and($patch->header('Content-Type'))->toBe(['application/json-patch+json'])
        ->and($patch->data()[3])->toBe(['op' => 'replace', 'path' => '/ExternalReference', 'value' => $name]);
    expect($this->row->fresh()->lot->name)->toBe('  '.$name.' suite');
});

it('does not replace a missing internal reference with the lot name or an old queued value', function () {
    $this->row->update(['internal_reference' => null]);
    $service = app(GlobalPlusAppointmentService::class);
    $payload = $service->demandPayload($this->row, $this->payload + ['title' => 'Ligne 1', 'sub_title' => 'Lot client']);

    expect($payload['title'])->toBe('Référence Interne')
        ->and($payload['subTitle'])->toBe('');
});

it('never substitutes the company or site name for a missing inspection owner in column B', function () {
    $this->row->update(['customer_last_name' => null, 'site_name' => 'Inspection building']);
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)->assertOk();
    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/Demande')
        && ! array_key_exists('nom', $request['lieuInspection'])
        && ! array_key_exists('prenom', $request['lieuInspection'])
        && ! array_key_exists('raisonSociale', $request['lieuInspection'])
        && $request['lieuInspection']['batiment'] === 'Inspection building'
        && $request['lieuInspection']['adresse'] === '12 Rue Inspection'
        && $request['beneficiaire']['nom'] === 'Beneficiaire SAS'
        && $request['beneficiaire']['prenom'] === 'Camille');
});

it('swaps columns B and I only in Global while preserving the first name addresses client and installer', function () {
    $this->row->update(['site_name' => 'Inspection building']);
    $this->getJson(route('planner.book.lots.appointments.global-plus.references', $this->row))->assertOk()
        ->assertJsonPath('default_title', 'Référence Interne')->assertJsonPath('default_sub_title', 'ALVEA-ACT-1616542/OP-2261616');
    ($this->submitAndRun)('planner.book.lots.appointments.global-plus.store', $this->payload)->assertOk();
    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/Demande')
        && $request['title'] === 'Référence Interne'
        && $request['subTitle'] === 'ALVEA-ACT-1616542/OP-2261616'
        && $request['lieuInspection']['nom'] === 'Martin'
        && $request['lieuInspection']['raisonSociale'] === 'Martin'
        && $request['lieuInspection']['batiment'] === 'Inspection building'
        && ! array_key_exists('prenom', $request['lieuInspection'])
        && $request['beneficiaire']['nom'] === 'Beneficiaire SAS'
        && $request['beneficiaire']['prenom'] === 'Camille'
        && $request['client']['id'] === 700
        && $request['entreprise']['id'] === 901);
});

it('does not guess between identical Global form versions or substitute a different sheet code', function (string $case) {
    $this->versions = $case === 'different'
        ? [['versionFormulaireId' => 3311, 'id' => 32, 'libelle' => 'BAR EN 102', 'actif' => true]]
        : [...$this->versions, ['versionFormulaireId' => 3311, 'id' => 32, 'libelle' => 'BAR EN 101', 'actif' => true]];
    expect(app(GlobalPlusAppointmentService::class)->referenceDataFor($this->row)['suggested_version_formulaire_id'])->toBeNull();
    Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/Demande'));
})->with(['different', 'ambiguous']);

it('restricts a dated lot row to its mapped Global form even after editing the request', function () {
    config(['crm.v2_enabled' => true]);
    $this->versions[] = ['versionFormulaireId' => 3311, 'id' => 32, 'libelle' => 'BAR EN 101 (2026)', 'actif' => true];
    $this->row->update(['engagement_date' => '2026-01-01']);
    $this->row->service->update(['valid_from' => '2026-01-01']);
    $url = route('manager.services.global-plus', $this->row->service);
    $this->putJson($url, ['remote_id' => 3311, 'scope' => $this->getJson($url)->assertOk()->json('scope')])->assertOk();
    $this->getJson(route('manager.lots.appointments.global-plus.references', $this->row))
        ->assertOk()->assertJsonCount(1, 'intervention_versions')
        ->assertJsonPath('intervention_versions.0.version_formulaire_id', 3311)
        ->assertJsonPath('suggested_version_formulaire_id', 3311);
    $this->postJson(route('manager.lots.appointments.global-plus.store', $this->row), $this->payload)
        ->assertUnprocessable();
    Bus::assertNotDispatched(CreateGlobalPlusDemandJob::class);
});

it('suggests only the lot delegataire and rejects a different existing client', function () {
    $this->row->lot->update(['delegataire' => 'DÉLÉGATAIRE GLOBAL']);
    $this->clients[] = ['adresseClient' => ['id' => 701, 'raisonSociale' => 'Beneficiaire SAS']];
    $references = app(GlobalPlusAppointmentService::class)->referenceDataFor($this->row);
    expect($references['suggested_client_address_id'])->toBe(700)
        ->and($references['matching_client_address_ids'])->toBe([700]);
    $this->payload['client_address_id'] = 701;
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertUnprocessable()->assertJsonPath('message', 'Le client Global+ sélectionné ne correspond pas au délégataire du lot : DÉLÉGATAIRE GLOBAL.');
    Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/Demande'));
});

it('prefers the saved organisation and form version for lot and native CRM exports', function () {
    config(['crm.v2_enabled' => true]);
    $classic = ExternalDelegataire::create(['source' => 'native', 'external_id' => 'mapping-client', 'kind' => 'client',
        'name' => 'Client classique', 'is_active' => true]);
    $delegate = ExternalDelegataire::create(['source' => 'native', 'external_id' => 'mapping-delegate', 'kind' => 'delegataire',
        'name' => 'Delegataire Global', 'is_active' => true]);
    $this->clients[] = ['adresseClient' => ['id' => 701, 'raisonSociale' => 'Organisation liée explicitement']];
    $this->versions[] = ['versionFormulaireId' => 3311, 'id' => 32, 'libelle' => 'Version liée explicitement', 'actif' => true];
    $save = function (string $route, $record, int $id): void {
        $url = route($route, $record);
        $scope = $this->getJson($url)->assertOk()->json('scope');
        $this->putJson($url, ['remote_id' => $id, 'scope' => $scope])->assertOk();
    };
    $save('manager.clients.global-plus', $classic, 700);
    $save('manager.clients.global-plus', $delegate, 701);
    $save('manager.services.global-plus', $this->row->service, 3311);
    $this->row->lot->update(['delegataire_id' => $delegate->id, 'delegataire' => $delegate->name]);

    foreach (['manager.lots.appointments.global-plus.references', 'planner.book.lots.appointments.global-plus.references'] as $route) {
        $this->getJson(route($route, $this->row))->assertOk()->assertJsonPath('matching_client_address_ids', [701])
            ->assertJsonPath('suggested_client_address_id', 701)->assertJsonPath('suggested_version_formulaire_id', 3311);
    }
    $this->postJson(route('manager.lots.appointments.global-plus.store', $this->row), $this->payload)->assertUnprocessable();
    $this->row->lot->update(['delegataire_id' => null]);
    $this->getJson(route('manager.lots.appointments.global-plus.references', $this->row))->assertOk()->assertJsonPath('suggested_client_address_id', 701);

    $dossier = Dossier::create(['reference' => 'TEST-GLOBAL-LINKS', 'client_id' => $classic->id, 'delegataire_id' => $delegate->id,
        'address' => 'Rue de test', 'postal_code' => '75001', 'city' => 'Paris']);
    $operation = $dossier->operations()->create(['service_id' => $this->row->service_id]);
    $url = route('v2.dossiers.global-plus.references', [$dossier, $operation]);
    $this->getJson($url)->assertOk()->assertJsonPath('suggested_client_address_id', 701)->assertJsonPath('suggested_version_formulaire_id', 3311);
    $dossier->update(['delegataire_id' => null]);
    $this->getJson($url)->assertOk()->assertJsonPath('suggested_client_address_id', 700);
    Http::assertNotSent(fn ($request) => $request->method() !== 'GET' && ! str_ends_with($request->url(), '/Auth/token'));
});

it('leaves the selection empty when a saved link no longer matches an available reference', function () {
    config(['crm.v2_enabled' => true]);
    $delegate = ExternalDelegataire::create(['source' => 'native', 'external_id' => 'stale-mapping-delegate', 'kind' => 'delegataire',
        'name' => 'Delegataire Global', 'is_active' => true]);
    $this->row->lot->update(['delegataire_id' => $delegate->id, 'delegataire' => $delegate->name]);
    $scope = app(GlobalPlusClient::class)->directoryScope();
    $delegate->forceFill(['global_plus_mapping' => ['id' => 700, 'scope' => str_repeat('0', 64), 'label' => 'Autre environnement']])->save();
    $this->row->service->forceFill(['global_plus_mapping' => ['id' => 3300, 'scope' => $scope, 'label' => 'Ancienne version']])->save();
    $url = route('manager.lots.appointments.global-plus.references', $this->row);

    $this->getJson($url)->assertOk()->assertJsonPath('matching_client_address_ids', [])
        ->assertJsonPath('suggested_client_address_id', null)->assertJsonPath('suggested_version_formulaire_id', null);

    $delegate->forceFill(['global_plus_mapping' => null])->save();
    $this->row->service->forceFill(['global_plus_mapping' => null])->save();
    $this->getJson($url)->assertOk()->assertJsonPath('suggested_client_address_id', 700)->assertJsonPath('suggested_version_formulaire_id', 3310);
});

it('matches the delegataire company name without matching the beneficiary company', function () {
    ExternalDelegataire::create(['source' => 'coffrac', 'external_id' => '1', 'name' => 'Delegataire TC', 'company_name' => 'Delegataire Global', 'is_active' => true]);
    $this->clients[] = ['adresseClient' => ['id' => 701, 'raisonSociale' => 'Beneficiaire SAS']];
    expect(app(GlobalPlusAppointmentService::class)->referenceDataFor($this->row)['suggested_client_address_id'])->toBe(700);
    unset($this->payload['client_delegataire_confirmed']);
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk();
});

it('does not silently match a beneficiary when the delegataire is absent from Global', function () {
    $this->clients[] = ['adresseClient' => ['id' => 701, 'raisonSociale' => 'Beneficiaire SAS']];
    expect(app(GlobalPlusAppointmentService::class)->referenceDataFor($this->row)['suggested_client_address_id'])->toBeNull();
    unset($this->payload['client_delegataire_confirmed']);
    $this->postJson(route('planner.book.lots.appointments.global-plus.store', $this->row), $this->payload)
        ->assertUnprocessable()->assertJsonPath('message', 'Confirme que le client Global+ sélectionné correspond bien au délégataire du lot, et non au bénéficiaire ou à l’installateur.');
    Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/Demande'));
});

it('leaves ambiguous delegataire matches for explicit selection', function () {
    $this->row->lot->update(['delegataire' => 'Delegataire Global']);
    $this->clients[] = ['adresseClient' => ['id' => 701, 'raisonSociale' => 'Delegataire Global']];
    $references = app(GlobalPlusAppointmentService::class)->referenceDataFor($this->row);
    expect($references['suggested_client_address_id'])->toBeNull()->and($references['matching_client_address_ids'])->toBe([700, 701]);
});

it('matches an assigned classic client by its identifier even when the legacy lot label is empty', function () {
    config(['crm.v2_enabled' => true]);
    $owner = ExternalDelegataire::create(['source' => 'native', 'external_id' => 'native-client-lot', 'kind' => 'client',
        'name' => 'Delegataire Global', 'is_active' => true]);
    $this->row->lot->update(['delegataire' => null, 'delegataire_id' => $owner->id]);
    $references = app(GlobalPlusAppointmentService::class)->referenceDataFor($this->row);
    expect($references['suggested_client_address_id'])->toBe(700)->and($references['delegataire'])->toBe('Delegataire Global');
});

it('identifies a forbidden assignment step and retries without duplicate demand or token renewal', function ($path, $stage, $method) {
    $this->forbiddenPath = $path;
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'appointment_failed');
    $this->row->refresh();
    $diagnostic = $this->row->global_plus_payload['appointment_assignment'];
    expect($diagnostic['stage'])->toBe($stage)->and($diagnostic['http_status'])->toBe(403)
        ->and($diagnostic['http_method'])->toBe($method)->and($diagnostic['api_path'])->toBe($path)
        ->and($this->row->global_plus_error_message)->toContain($method.' '.$path, 'HTTP 403')
        ->and($diagnostic['patch_accepted_at'] !== null)->toBe($stage === 'verify_assignment');
    if ($stage === 'resolve_intervention') {
        expect($this->row->global_plus_intervention_id)->toBeNull();
        Http::assertNotSent(fn ($request) => $request->method() === 'PATCH');
    }
    $this->forbiddenPath = null;
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'created');
    expect(Http::recorded(fn ($request) => $request->url() === 'https://global-plus.test/api/Demande'))->toHaveCount(1)
        ->and(Http::recorded(fn ($request) => str_ends_with($request->url(), '/Auth/token')))->toHaveCount(1)
        ->and(Http::recorded(fn ($request) => str_ends_with($request->url(), '/Intervention/ByDemande/5637')))->toHaveCount(3);
})->with([
    ['/api/Intervention/ByDemande/5637', 'resolve_intervention', 'GET'],
    ['/api/Intervention/Patch/8123', 'assign_technician', 'PATCH'],
]);

it('requires an explicit Global client before creating a demand', function () {
    unset($this->payload['client_address_id']);
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertUnprocessable()->assertJsonValidationErrors('client_address_id');
    Http::assertNothingSent();
});

it('warns about unconfirmed assignment and retries without creating another demand even after document sync', function ($mismatch) {
    $expected = $this->remote;
    $this->remote[$mismatch] = $mismatch === 'idControleur' ? null : '2026-10-01T14:00:00';
    $service = app(GlobalPlusAppointmentService::class);
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.can_create_global_plus', true)
        ->assertJsonPath('appointment.global_plus_status', 'appointment_failed');
    $service->syncDocuments($this->row->refresh());
    expect($this->row->refresh()->global_plus_status)->toBe('appointment_failed');
    $this->remote = $expected;
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'created');
    expect(Http::recorded(fn ($request) => $request->method() === 'POST' && $request->url() === 'https://global-plus.test/api/Demande'))->toHaveCount(1);
})->with(['idControleur', 'dateIntervention']);

it('does not assign an ambiguous intervention', function () {
    $this->interventionList = [$this->remote, ['id' => 9999, 'idDemande' => 5637]];
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk();
    Http::assertNotSent(fn ($request) => $request->method() === 'PATCH');
});

it('blocks concurrent creation requests', function () {
    $lock = Cache::lock('global_plus:lot_appointment:'.$this->row->id, 300);
    $lock->get();
    try {
        ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
            ->assertUnprocessable()->assertJsonPath('message', 'Un envoi Global+ est déjà en cours pour ce dossier.');
        Http::assertNothingSent();
    } finally {
        $lock->release();
    }
});

it('retries only assignment without requiring or changing the existing client', function ($routeName) {
    $this->forbiddenPath = '/api/Intervention/Patch/8123';
    ($this->submitAndRun)($routeName, $this->payload)->assertOk();
    $this->forbiddenPath = null;
    ($this->submitAndRun)($routeName, ['controller_id' => 2198])->assertOk();
    expect(data_get($this->row->refresh()->global_plus_payload, 'last_request.client.id'))->toBe(700);
    Http::assertSentCount(11);
    $patches = Http::recorded(fn ($request) => $request->method() === 'PATCH');
    expect($patches)->toHaveCount(2);
    foreach ($patches as [$patch]) {
        expect($patch->data()[3])->toBe(['op' => 'replace', 'path' => '/ExternalReference', 'value' => 'Lot client']);
    }
    expect(Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/Demande')))->toHaveCount(1);
})->with(['manager.lots.appointments.global-plus.store', 'planner.book.lots.appointments.global-plus.store']);

it('queues creation then delayed assignment and rejects duplicate submissions while pending', function () {
    $this->postJson(route('manager.lots.appointments.global-plus.store', $this->row), $this->payload)
        ->assertAccepted()->assertJsonPath('appointment.global_plus_processing', true)
        ->assertJsonPath('appointment.can_create_global_plus', false);
    $this->postJson(route('manager.lots.appointments.global-plus.store', $this->row), $this->payload)->assertAccepted();
    Bus::assertChained([CreateGlobalPlusDemandJob::class, AssignGlobalPlusTechnicianJob::class]);
    Bus::assertDispatchedTimes(CreateGlobalPlusDemandJob::class, 1);
    Http::assertNotSent(fn ($request) => in_array($request->method(), ['PATCH', 'POST']) && ! str_ends_with($request->url(), '/Auth/token'));
    $creation = Bus::dispatched(CreateGlobalPlusDemandJob::class)->first();
    expect($creation->connection)->toBe('database')->and($creation->tries)->toBe(1);
    $assignment = unserialize($creation->chained[0]);
    expect($assignment->delay)->toBe(10)->and($assignment->backoff())->toBe([15, 30, 60, 120]);
    $creation->handle(app(GlobalPlusAppointmentService::class));
    expect($this->row->refresh()->global_plus_demand_id)->toBe('5637')
        ->and($this->row->global_plus_status)->toBe('appointment_pending');
    Http::assertNotSent(fn ($request) => $request->method() === 'PATCH');
    $assignment->handle(app(GlobalPlusAppointmentService::class));
    $this->getJson(route('manager.lots.appointments.global-plus.status', $this->row))
        ->assertOk()->assertJsonPath('appointment.global_plus_processing', false)
        ->assertJsonPath('appointment.global_plus_status', 'created');
    $creation->handle(app(GlobalPlusAppointmentService::class));
    $assignment->handle(app(GlobalPlusAppointmentService::class));
    expect(Http::recorded(fn ($request) => $request->url() === 'https://global-plus.test/api/Demande'))->toHaveCount(1);
    expect(Http::recorded(fn ($request) => $request->method() === 'PATCH'))->toHaveCount(1);
});

it('retries assignment when the created intervention is not immediately visible', function () {
    $this->postJson(route('manager.lots.appointments.global-plus.store', $this->row), $this->payload)->assertAccepted();
    $creation = Bus::dispatched(CreateGlobalPlusDemandJob::class)->first();
    $creation->handle(app(GlobalPlusAppointmentService::class));
    $assignment = unserialize($creation->chained[0]);
    $this->interventionList = [];
    expect(fn () => $assignment->handle(app(GlobalPlusAppointmentService::class)))
        ->toThrow(GlobalPlusAssignmentPendingException::class);
    expect($this->row->refresh()->global_plus_status)->toBe('appointment_pending');
    app(GlobalPlusAppointmentService::class)->syncDocuments($this->row);
    expect($this->row->refresh()->global_plus_status)->toBe('appointment_pending');
    $this->interventionList = 'default';
    $assignment->handle(app(GlobalPlusAppointmentService::class));
    expect($this->row->refresh()->global_plus_status)->toBe('created');
    expect(Http::recorded(fn ($request) => $request->url() === 'https://global-plus.test/api/Demande'))->toHaveCount(1);
});

it('preserves the remote demand and reports failure after assignment retries are exhausted', function () {
    $this->interventionList = [];
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'appointment_failed')
        ->assertJsonPath('appointment.can_create_global_plus', true);
    expect(Http::recorded(fn ($request) => str_ends_with($request->url(), '/Intervention/ByDemande/5637')))->toHaveCount(5);
    expect($this->row->refresh()->global_plus_demand_id)->toBe('5637');
    expect($this->row->global_plus_error_message)->toContain('Affectation arrêtée après les tentatives automatiques', 'Diagnostic :');
    expect(data_get($this->row->global_plus_payload, 'appointment_assignment.list_interventions.count'))->toBe(0);
    expect($this->globalPlusLogs->hasErrorThatContains('traitement arrêté'))->toBeTrue();
});

it('resolves the intervention directly through ByDemande for supported response shapes', function ($response) {
    $this->interventionList = $response;
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'appointment_sent');
    expect(data_get($this->row->refresh()->global_plus_payload, 'appointment_assignment.resolution_source'))->toBe('intervention_by_demande');
    $calls = Http::recorded()->map(fn ($call) => $call[0]->method().' '.$call[0]->url())->values()->all();
    expect(array_search('GET https://global-plus.test/api/Intervention/ByDemande/5637', $calls, true))
        ->toBeLessThan(array_search('PATCH https://global-plus.test/api/Intervention/Patch/8123', $calls, true));
    Http::assertSent(fn ($request) => $request->method() === 'GET'
        && $request->url() === 'https://global-plus.test/api/Intervention/ByDemande/5637');
})->with([
    'list' => [[['id' => 8123, 'idDemande' => 5637]]],
    'object' => [['id' => 8123, 'idDemande' => 5637]],
    'items list' => [['items' => [['id' => 8123, 'idDemande' => 5637]]]],
    'data object' => [['data' => ['id' => 8123, 'idDemande' => 5637]]],
]);

it('uses the scoped route for an ID-only response without claiming confirmed assignment', function ($response) {
    $this->interventionList = $response;
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'appointment_sent');
    expect(data_get($this->row->refresh()->global_plus_payload, 'appointment_assignment.list_interventions.missing_demand_id'))->toBe(1);
})->with([
    'object' => [['id' => 8123]],
    'items list' => [['items' => [['id' => 8123]]]],
]);

it('never patches an intervention explicitly belonging to another demand including stored IDs', function ($stored) {
    $this->remote['idDemande'] = 9999;
    if ($stored) {
        $this->row->update(['global_plus_demand_id' => '5637', 'global_plus_intervention_id' => '8123', 'global_plus_status' => 'appointment_failed']);
    }
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'appointment_failed');
    expect(data_get($this->row->refresh()->global_plus_payload, 'appointment_assignment.stage'))->toBe('resolve_intervention');
    Http::assertNotSent(fn ($request) => $request->method() === 'PATCH');
})->with([false, true]);

it('rejects malformed mismatched or ambiguous lists rather than guessing an intervention', function ($list) {
    $this->interventionList = $list;
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'appointment_failed');
    Http::assertNotSent(fn ($request) => $request->method() === 'PATCH');
    expect(Http::recorded(fn ($request) => str_contains($request->url(), 'ByDemande')))->toHaveCount(1);
})->with([
    'unknown envelope' => [['unexpected' => 'value']],
    'invalid id' => [[['id' => '8123-invalid', 'idDemande' => 5637]]],
    'wrong demand' => [[['id' => 8123, 'idDemande' => 9999]]],
    'ambiguous' => [[['id' => 8123, 'idDemande' => 5637], ['id' => 9999, 'idDemande' => 5637]]],
]);

it('records a forbidden scoped list explicitly without retries or another creation', function () {
    $this->interventionList = [];
    $this->interventionListStatus = 403;
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'appointment_failed');
    $diagnostic = data_get($this->row->refresh()->global_plus_payload, 'appointment_assignment');
    expect($diagnostic['http_status'])->toBe(403)
        ->and($diagnostic['api_path'])->toBe('/api/Intervention/ByDemande/5637');
    expect(Http::recorded(fn ($request) => str_contains($request->url(), 'ByDemande')))->toHaveCount(1);
    Http::assertNotSent(fn ($request) => $request->method() === 'PATCH');
});

it('keeps the dedicated diagnostics free of client fields document content and secrets', function () {
    $this->interventionList = [['id' => 0, 'idDemande' => 5637, 'email' => 'private@example.test', 'token' => 'PRIVATE-TOKEN', 'adresseJson' => 'PERSONAL-ADDRESS', 'fileContent' => 'PRIVATE-DOCUMENT']];
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)->assertOk();
    $logs = json_encode($this->globalPlusLogs->getRecords());
    expect($logs)->toContain('workflow_id', 'attempt', 'invalid', 'http_status', 'ByDemande')
        ->not->toContain('PERSONAL-ADDRESS', 'PRIVATE-DOCUMENT', 'private@example.test', 'PRIVATE-TOKEN', 'fake-token', 'client@example.test', 'Camille');
});

it('retries an empty or not yet available ByDemande response without recreating the demand', function ($response, $status) {
    $this->interventionList = $response;
    $this->interventionListStatus = $status;
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'appointment_failed');
    expect(Http::recorded(fn ($request) => str_contains($request->url(), 'ByDemande')))->toHaveCount(5);
    expect(Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/Demande')))->toHaveCount(1);
    Http::assertNotSent(fn ($request) => $request->method() === 'PATCH');
})->with([
    'null' => [null, 200],
    'not found yet' => [[], 404],
    'no content yet' => [null, 204],
]);

it('distinguishes a verification refusal after an accepted patch', function () {
    $this->verificationForbidden = true;
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'appointment_failed');
    $diagnostic = data_get($this->row->refresh()->global_plus_payload, 'appointment_assignment');
    expect($diagnostic['stage'])->toBe('verify_assignment')->and($diagnostic['patch_accepted_at'])->not->toBeNull();
});

it('stores the actual worker attempt with the resolution diagnostics', function () {
    $this->postJson(route('manager.lots.appointments.global-plus.store', $this->row), $this->payload)->assertAccepted();
    $creation = Bus::dispatched(CreateGlobalPlusDemandJob::class)->first();
    $creation->handle(app(GlobalPlusAppointmentService::class));
    $assignment = unserialize($creation->chained[0]);
    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('attempts')->andReturn(3);
    $assignment->setJob($queueJob);
    $this->interventionList = [];
    expect(fn () => $assignment->handle(app(GlobalPlusAppointmentService::class)))->toThrow(GlobalPlusAssignmentPendingException::class);
    $diagnostic = data_get($this->row->refresh()->global_plus_payload, 'appointment_assignment');
    expect($diagnostic['attempt'])->toBe(3)->and($diagnostic['max_attempts'])->toBe(5)
        ->and($diagnostic['list_interventions']['count'])->toBe(0);
});

it('does not recreate a demand when its POST outcome is uncertain', function () {
    Http::fake(['https://global-plus.test/api/Demande' => Http::failedConnection()]);
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'creation_uncertain')
        ->assertJsonPath('appointment.can_create_global_plus', false);
    Bus::assertDispatchedTimes(CreateGlobalPlusDemandJob::class, 1);
    $this->postJson(route('manager.lots.appointments.global-plus.store', $this->row), $this->payload)->assertUnprocessable();
    Bus::assertDispatchedTimes(CreateGlobalPlusDemandJob::class, 1);
    Http::assertNotSent(fn ($request) => $request->method() === 'PATCH');
});

it('shows which lot fields Global Plus rejected without exposing submitted values or retrying', function () {
    $this->demandResponse = Http::response([
        'title' => 'One or more validation errors occurred.',
        'errors' => [
            'Beneficiaire.Nom' => ['The Nom field is required.'],
            '$.client.id' => ['The JSON value could not be converted to System.Int32. Path: $.client.id. Value: private-value@example.test'],
            'Files[0].FileName' => ['The field FileName must be a string with a maximum length of 100.'],
            'Entreprise.Siren' => ['Unrecognized business rule for secret-siren-value.'],
            'private-field@example.test' => ['The field is required.'],
        ],
    ], 400);

    $message = 'Demande refusée par Global+ (HTTP 400) : Beneficiaire.Nom : champ obligatoire ; client.id : type de valeur incompatible ; Files[0].FileName : maximum 100 caractères ; Entreprise.Siren : valeur refusée (motif non reconnu) (POST /api/Demande)';

    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)
        ->assertOk()->assertJsonPath('appointment.global_plus_status', 'failed')
        ->assertJsonPath('appointment.global_plus_error_message', $message);
    expect($this->row->refresh()->global_plus_error_message)->toBe($message);
    expect(json_encode($this->globalPlusLogs->getRecords()))
        ->not->toContain('private-value@example.test', 'private-field@example.test', 'secret-siren-value');
    expect(Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/Demande')))->toHaveCount(1);
    Http::assertNotSent(fn ($request) => $request->method() === 'PATCH');
});

it('preserves the Global Plus validation detail in the native dossier', function () {
    config(['crm.v2_enabled' => true]);
    Bus::fake([ExportDossierToGlobalPlus::class]);
    $dossier = Dossier::create(['reference' => 'TEST-GLOBAL-REFUSED', 'last_name' => 'Martin',
        'address' => '12 Rue Inspection', 'postal_code' => '60110', 'city' => 'Esches']);
    $appointment = $this->row->appointment;
    $operation = $dossier->operations()->create(['service_id' => $appointment->service_id]);
    $appointment->forceFill(['dossier_operation_id' => $operation->id, 'status' => Appointment::STATUS_SCHEDULED])->save();
    $this->row->update(['appointment_id' => null]);
    $this->demandResponse = Http::response([
        'title' => 'One or more validation errors occurred.',
        'errors' => ['Beneficiaire.CodePostal' => 'Le format du code postal est invalide.'],
    ], 422);

    $this->postJson(route('v2.dossiers.global-plus.store', [$dossier, $operation]), $this->payload)->assertAccepted();
    $job = Bus::dispatched(ExportDossierToGlobalPlus::class)->sole();
    $job->handle(app(DossierGlobalPlus::class));
    $job->handle(app(DossierGlobalPlus::class));
    $this->getJson(route('v2.dossiers.global-plus.show', [$dossier, $operation]))->assertOk()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('error', 'Demande refusée par Global+ (HTTP 422) : Beneficiaire.CodePostal : format non accepté (POST /api/Demande)');
    expect(Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/Demande')))->toHaveCount(1);
});

it('does not expose raw Global Plus rejection bodies when the API gives no usable field', function () {
    $this->demandResponse = Http::response('Unexpected body with private values', 400);

    try {
        app(GlobalPlusClient::class)->createDemandReceipt([]);
        test()->fail('The Global+ rejection should throw.');
    } catch (GlobalPlusApiException $error) {
        expect($error->getMessage())->toBe('Demande refusée par Global+ (HTTP 400). Global+ ne précise pas le champ refusé. (POST /api/Demande)')
            ->and($error->requestContext())->toBe(['http_status' => 400, 'http_method' => 'POST', 'api_path' => '/api/Demande']);
    }
});

it('does not let an obsolete assignment job overwrite a newer workflow', function () {
    $this->postJson(route('manager.lots.appointments.global-plus.store', $this->row), $this->payload)->assertAccepted();
    $creation = Bus::dispatched(CreateGlobalPlusDemandJob::class)->first();
    $creation->handle(app(GlobalPlusAppointmentService::class));
    $assignment = unserialize($creation->chained[0]);
    $this->row->refresh()->update(['global_plus_payload' => array_replace_recursive($this->row->global_plus_payload, ['workflow' => ['id' => 'newer-operation']])]);
    $assignment->handle(app(GlobalPlusAppointmentService::class));
    $assignment->failed(new RuntimeException('Old failure'));
    Http::assertNotSent(fn ($request) => $request->method() === 'PATCH');
    expect($this->row->refresh()->global_plus_status)->toBe('appointment_pending');
});

it('preserves the exact sent installer even when the directory no longer matches', function ($routeName) {
    $this->forbiddenPath = '/api/Intervention/Patch/8123';
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)->assertOk();
    $sent = data_get($this->row->refresh()->global_plus_payload, 'last_request.entreprise');
    $this->row->update(['installer_name' => 'Different company', 'installer_siren' => '111222333']);
    $this->getJson(route($routeName, $this->row))->assertOk()
        ->assertJsonPath('suggested_installer_address_id', null)
        ->assertJsonPath('existing_installer.address_id', 901)
        ->assertJsonPath('existing_installer.name', $sent['raisonSociale'])
        ->assertJsonPath('existing_installer.siren', $sent['siren']);
    $this->forbiddenPath = null;
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', ['controller_id' => 2198])->assertOk();
    expect(data_get($this->row->refresh()->global_plus_payload, 'last_request.entreprise'))->toBe($sent);
})->with(['manager.lots.appointments.global-plus.references', 'planner.book.lots.appointments.global-plus.references']);

it('restores manual installer details without silently replacing them with a directory match', function () {
    $this->payload = array_replace($this->payload, [
        'installer_address_id' => null, 'installer_name' => 'Manual installer',
        'installer_address' => '12 Rue Test', 'installer_postal_code' => '75002',
        'installer_city' => 'Paris', 'installer_phone' => '0612345678', 'installer_siren' => '348808007',
    ]);
    $this->forbiddenPath = '/api/Intervention/Patch/8123';
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)->assertOk();
    $references = app(GlobalPlusAppointmentService::class)->referenceDataFor($this->row->refresh());
    expect($references['existing_installer'])->toBe([
        'address_id' => 0, 'name' => 'Manual installer', 'siren' => '348808007',
        'address' => '12 Rue Test', 'postal_code' => '75002', 'city' => 'Paris', 'phone' => '0612345678',
    ])->and($references['suggested_installer_address_id'])->toBe(901);
});

it('keeps an ID-only successful PATCH distinct from a verified assignment after document sync', function () {
    $this->interventionList = [['id' => 8123]];
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)->assertOk()
        ->assertJsonPath('appointment.global_plus_status', 'appointment_sent')
        ->assertJsonPath('appointment.global_plus_status_label', 'Affectation envoyée, non vérifiée')
        ->assertJsonPath('appointment.global_plus_error_message', null)
        ->assertJsonPath('appointment.global_plus_processing', false)
        ->assertJsonPath('appointment.can_create_global_plus', false);
    $diagnostic = data_get($this->row->refresh()->global_plus_payload, 'appointment_assignment');
    expect($diagnostic['stage'])->toBe('accepted_unverified')
        ->and($diagnostic['patch_accepted_at'])->not->toBeNull()
        ->and($diagnostic['confirmed_at'])->toBeNull()
        ->and($diagnostic['verification']['controller_matches'])->toBeNull();
    expect(Http::recorded(fn ($request) => $request->method() === 'PATCH'))->toHaveCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'PATCH' && $request->data() === [
        ['op' => 'replace', 'path' => '/idControleur', 'value' => 2198],
        ['op' => 'replace', 'path' => '/dateIntervention', 'value' => '2026-10-01T10:00:00'],
        ['op' => 'replace', 'path' => '/dateInterventionEnd', 'value' => '2026-10-01T11:30:00'],
        ['op' => 'replace', 'path' => '/ExternalReference', 'value' => 'Lot client'],
    ]);
    app(GlobalPlusAppointmentService::class)->syncDocuments($this->row);
    expect($this->row->refresh()->global_plus_status)->toBe('appointment_sent');
});

it('does not accept partial verification with an explicit controller mismatch', function () {
    $this->interventionList = [['id' => 8123, 'idControleur' => 9999]];
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', $this->payload)->assertOk()
        ->assertJsonPath('appointment.global_plus_status', 'appointment_failed');
    expect(data_get($this->row->refresh()->global_plus_payload, 'appointment_assignment.verification.controller_matches'))->toBeFalse();
});

it('rejects an obsolete stored intervention instead of patching it or another intervention', function () {
    $this->row->update(['global_plus_demand_id' => '5637', 'global_plus_intervention_id' => '9999', 'global_plus_status' => 'appointment_failed']);
    ($this->submitAndRun)('manager.lots.appointments.global-plus.store', ['controller_id' => 2198])->assertOk()
        ->assertJsonPath('appointment.global_plus_status', 'appointment_failed');
    Http::assertNotSent(fn ($request) => $request->method() === 'PATCH');
});
