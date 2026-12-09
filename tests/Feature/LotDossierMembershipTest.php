<?php

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\ExternalDelegataire;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\LotAppointmentRequest;
use App\Models\Service;
use App\Models\User;
use App\Services\Crm\ClientAccess;
use App\Services\Crm\DossierLotReference;
use App\Services\Crm\LotClientAssignment;
use App\Services\Crm\LotDossiers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    $this->travelTo(now()->setDate(2026, 12, 9)->setTime(12, 0));
    Http::preventStrayRequests();
    Mail::fake();
    Queue::fake();
    Storage::fake('local');
    $this->manager = User::factory()->create(['role' => 0, 'admin' => false]);
    $this->technician = User::factory()->create(['role' => 2, 'admin' => false]);
    $this->org = ExternalDelegataire::create(['source' => 'native', 'external_id' => 'membership-org',
        'name' => 'Délégataire test', 'kind' => 'delegataire', 'is_active' => true]);
    $this->other = ExternalDelegataire::create(['source' => 'native', 'external_id' => 'membership-other',
        'name' => 'Autre délégataire', 'kind' => 'delegataire', 'is_active' => true]);
    $this->delegate = fn (ExternalDelegataire $org) => User::factory()->create([
        'role' => User::ROLE_EXTERNAL, 'admin' => false, 'external_client_id' => $org->id,
        'portal_enabled' => true, 'portal_permissions' => ClientAccess::defaults('delegataire'),
    ]);
    $this->service = Service::create(['name' => 'Contrôle test', 'type' => Service::TYPE_COFFRAC, 'average_duration_minutes' => 60]);
    $this->makeDossier = function (string $reference, ?ExternalDelegataire $org = null): Dossier {
        $dossier = Dossier::create(['reference' => $reference, 'delegataire_id' => ($org ?? $this->org)->id,
            'first_name' => 'Camille', 'last_name' => $reference, 'address' => '21 rue Test', 'postal_code' => '69001', 'city' => 'Lyon']);
        $dossier->operations()->forceCreate(['service_id' => $this->service->id, 'legacy_status' => 'PRISE DE RDV']);

        return $dossier;
    };
    $this->makeLot = fn (array $attrs = []) => Lot::create([
        'name' => 'Lot existant', 'type' => Lot::TYPE_FULL_CONTROL, 'service_id' => $this->service->id,
        'created_by' => $this->manager->id, 'delegataire_id' => $this->org->id, 'status' => Lot::STATUS_IN_PROGRESS, ...$attrs,
    ]);
    $this->data = ['name' => 'Lot reconstitué', 'type' => Lot::TYPE_FULL_CONTROL, 'service_id' => $this->service->id,
        'delegataire_id' => $this->org->id, 'received_at' => '2026-12-09'];
});

afterEach(function () {
    Http::assertNothingSent();
    Mail::assertNothingOutgoing();
    Queue::assertNothingPushed();
    expect(LotAppointmentRequest::count())->toBe(0);
});

it('creates a lot without an import, preserving the original dossiers, planning and report access', function () {
    $scheduled = ($this->makeDossier)('TEST-RDV');
    $pending = ($this->makeDossier)('TEST-ATTENTE');
    $operation = $scheduled->operations()->sole();
    $operation->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
    $appointment = $operation->appointments()->forceCreate([
        'technician_id' => $this->technician->id, 'service_id' => $this->service->id, 'created_by' => $this->manager->id,
        'status' => Appointment::STATUS_SCHEDULED, 'customer_first_name' => 'Camille', 'customer_last_name' => 'Test',
        'customer_phone' => '', 'address' => $scheduled->address,
        'starts_at' => '2026-12-10 14:30:00', 'ends_at' => '2026-12-10 15:30:00', 'duration_minutes' => 60,
    ]);
    $path = 'crm/dossiers/'.$scheduled->id.'/test.pdf';
    Storage::disk('local')->put($path, file_get_contents(__DIR__.'/../Fixtures/documents/preview.pdf'));
    $report = $scheduled->documents()->create(['document_type' => 'report', 'mime_type' => 'application/pdf',
        'name' => 'Rapport test', 'path' => $path, 'size' => 256, 'dossier_operation_id' => $operation->id,
        'delegataire_visible' => false]);
    $operation->forceFill(['report_document_id' => $report->id])->save();
    $this->actingAs($this->manager)->get(route('manager.lots'))->assertOk()->assertSee('Créer depuis des dossiers');
    $this->get(route('manager.lots.from-dossiers', ['dossier' => $pending->id]))->assertOk()
        ->assertViewHas('selected', fn ($selected) => $selected->pluck('id')->all() === [$pending->id]);
    $this->post(route('manager.lots.from-dossiers.store'), [...$this->data, 'dossiers' => [$scheduled->id, $pending->id]])
        ->assertSessionHasNoErrors();
    $lot = Lot::sole();
    expect($lot->original_file_path)->toBeNull()->and($lot->total_rows)->toBe(2)
        ->and(Dossier::count())->toBe(2)->and(Appointment::count())->toBe(1)
        ->and($lot->appointments()->where('dossier_operation_id', $operation->id)->sole()->appointment_id)->toBe($appointment->id)
        ->and(DossierLotReference::value($pending))->toBe($lot->name)
        ->and($operation->fresh()->report_document_id)->toBe($report->id);
    $this->get(route('manager.lots.show', $lot))->assertOk()->assertSee('TEST-ATTENTE')->assertSee(route('v2.documents.download', [$report, 'preview' => 1]));
    $this->org->update(['portal_categories' => ['awaiting_visit', 'pending']]);
    $this->actingAs(($this->delegate)($this->org))->get(route('client.lots.show', $lot))->assertOk()
        ->assertSee('TEST-ATTENTE')->assertSee('10/12/2026 14:30')->assertSee('Demander l’annulation')
        ->assertDontSee('Ouvrir le rapport');
    $report->update(['delegataire_visible' => true]);
    $this->get(route('client.lots.show', $lot))->assertOk()->assertSee('Ouvrir le rapport');
    $this->actingAs(($this->delegate)($this->other))->get(route('client.lots.show', $lot))->assertNotFound();

    $this->actingAs($this->manager)->delete(route('manager.lots.destroy', $lot))->assertSessionHasNoErrors();
    $this->assertNotSoftDeleted($scheduled);
    $this->assertNotSoftDeleted($pending);
    $this->assertNotSoftDeleted($appointment);
    $this->assertModelExists($report);
    expect(DossierLotReference::value($pending))->toBeNull();
});

it('offers only compatible lots and rejects a second attachment even to another lot', function () {
    $dossier = ($this->makeDossier)('VOLANT');
    $lot = ($this->makeLot)();
    $available = ($this->makeLot)(['name' => 'Deuxième lot']);
    $archive = ($this->makeLot)(['name' => 'Lot archivé', 'status' => Lot::STATUS_ARCHIVED]);
    $other = ($this->makeLot)(['name' => 'Lot autre organisation', 'delegataire_id' => $this->other->id]);
    $edit = route('v2.dossiers.lot.edit', $dossier);
    $attach = route('v2.dossiers.lot.update', $dossier);
    $this->actingAs($this->manager)->get(route('v2.dossiers.show', $dossier))->assertOk()->assertSee('Rattacher à un lot');
    $this->get($edit)->assertOk()->assertSee($lot->name)->assertDontSee($other->name)->assertDontSee($archive->name);
    $this->putJson($attach, ['lot_id' => $other->id])->assertUnprocessable();
    $this->putJson($attach, ['lot_id' => $archive->id])->assertUnprocessable();
    $this->put($attach, ['lot_id' => $lot->id])->assertRedirect(route('v2.dossiers.show', $dossier))->assertSessionHasNoErrors();
    $this->get(route('v2.dossiers.show', $dossier))->assertOk()->assertSee('Voir le lot')->assertDontSee('Rattacher à un lot');
    $this->putJson($attach, ['lot_id' => $available->id])->assertUnprocessable();
    expect(LotAppointment::count())->toBe(1);
    expect(fn () => app(LotClientAssignment::class)->update($this->manager, $lot, ['delegataire_id' => $this->other->id]))
        ->toThrow(ValidationException::class);
});

it('filters candidates and rolls back a bulk creation when any dossier is incompatible', function () {
    $eligible = ($this->makeDossier)('ELIGIBLE');
    $foreign = ($this->makeDossier)('HORS-SCOPE', $this->other);
    $ambiguous = ($this->makeDossier)('AMBIGU');
    $ambiguous->operations()->create(['source' => 'coffrac', 'service_id' => $this->service->id]);
    $scope = ['service_id' => $this->service->id, 'delegataire_id' => $this->org->id];
    $search = route('manager.lots.from-dossiers.search', [...$scope, 'q' => 'Camille ELIGIBLE']);
    $this->actingAs(($this->delegate)($this->org))->getJson($search)->assertForbidden();
    $this->actingAs($this->manager)->getJson($search)->assertOk()->assertJsonCount(1, 'dossiers')
        ->assertJsonPath('dossiers.0.id', $eligible->id);
    $this->getJson(route('manager.lots.from-dossiers.search', $scope))->assertOk()->assertJsonCount(1, 'dossiers');
    $this->postJson(route('manager.lots.from-dossiers.store'), [...$this->data, 'dossiers' => [$eligible->id, $foreign->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('dossiers');
    expect(Lot::count())->toBe(0)->and(LotAppointment::count())->toBe(0)
        ->and($eligible->fresh()->version)->toBe(1);
});

it('keeps linked dossiers but removes imported dossiers when deleting a mixed lot', function () {
    $floating = ($this->makeDossier)('DOSSIER-PREEXISTANT');
    $lot = ($this->makeLot)();
    $imported = app(LotDossiers::class)->prepare($lot->appointments()->create([
        'customer_name' => 'Import', 'address' => '12 rue Test', 'status' => LotAppointment::STATUS_PENDING,
    ]))->dossier;
    $oldLabel = 'Libellé historique indépendant';
    $floating->update(['legacy_lot_name' => $oldLabel]);
    $this->actingAs($this->manager)->put(route('v2.dossiers.lot.update', $floating), ['lot_id' => $lot->id])->assertSessionHasNoErrors();
    expect(DossierLotReference::value($floating))->toBe($lot->name);
    app(LotClientAssignment::class)->update($this->manager, $lot, ['name' => 'Lot renommé']);
    expect(DossierLotReference::value($floating))->toBe('Lot renommé');
    $this->delete(route('manager.lots.destroy', $lot))->assertSessionHasNoErrors();
    $this->assertSoftDeleted($imported);
    $this->assertNotSoftDeleted($floating);
    expect(DossierLotReference::value($floating))->toBe($oldLabel);
});
