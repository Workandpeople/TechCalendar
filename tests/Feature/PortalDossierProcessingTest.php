<?php

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\ExternalDelegataire;
use App\Models\Lot;
use App\Models\Service;
use App\Models\User;
use App\Services\Crm\PortalCategoryAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    $organisation = fn (string $kind) => ExternalDelegataire::create(['source' => 'native', 'external_id' => $kind,
        'name' => ucfirst($kind).' test', 'kind' => $kind, 'is_active' => true, 'portal_categories' => array_keys(PortalCategoryAccess::catalogue())]);
    $this->delegate = $organisation('delegataire');
    $this->partner = $organisation('client');
    $this->account = fn (ExternalDelegataire $org) => User::factory()->create(['role' => User::ROLE_EXTERNAL, 'admin' => false,
        'external_client_id' => $org->id, 'portal_enabled' => true, 'must_change_password' => false, 'portal_permissions' => ['lots' => true]]);
    $this->delegateUser = ($this->account)($this->delegate);
    $this->partnerUser = ($this->account)($this->partner);
    $this->admin = User::factory()->create(['role' => 0, 'admin' => true, 'must_change_password' => false]);
    $service = Service::create(['type' => Service::TYPE_COFFRAC, 'name' => 'Fiche CEE fictive', 'average_duration_minutes' => 30]);
    $this->makeDossier = function (string $reference, string $state, array $attributes = []) use ($service): Dossier {
        $dossier = Dossier::create($attributes + ['reference' => $reference, 'company_name' => $reference, 'address' => 'Rue de test',
            'city' => 'Paris', 'delegataire_id' => $this->delegate->id, 'client_id' => $this->partner->id]);
        $dossier->operations()->create(['service_id' => $service->id])->forceFill(['legacy_status' => $state])->save();

        return $dossier;
    };
    $this->report = ($this->makeDossier)('Rapport fictif', 'RAPPORT GENIUS', ['installer_name' => 'Atelier Solo']);
    $this->pending = ($this->makeDossier)('Inspection fictive', 'PRISE DE RDV');
});

it('keeps processing controls for non-conformities and isolates report outcomes by audience', function () {
    $case = ($this->makeDossier)('NC fictive', 'NON CONFORMITES');
    $this->actingAs($this->delegateUser)->get(route('client.dossiers', ['status' => 'non_compliant']))
        ->assertOk()->assertSee('NC fictive')->assertSee('name="processing"', false)->assertSee('data-portal-dossier-processing', false);
    $this->putJson(route('client.dossiers.processing', $case), ['processed' => true])->assertOk();
    $this->get(route('client.dossiers', ['status' => 'non_compliant', 'processing' => 'pending']))->assertOk()->assertDontSee('NC fictive');
    $this->report->documents()->create(['dossier_operation_id' => $this->report->operations()->sole()->id,
        'name' => 'Résultat', 'document_type' => 'report', 'path' => 'test.pdf', 'mime_type' => 'application/pdf', 'size' => 256,
        'control_outcome' => 'unsatisfactory', 'client_visible' => false, 'delegataire_visible' => true]);
    $url = route('client.dossiers', ['status' => 'report']);
    $this->delegateUser->forceFill(['portal_permissions' => ['documents' => true]])->save();
    $this->partnerUser->forceFill(['portal_permissions' => ['documents' => true]])->save();
    $this->actingAs($this->delegateUser)->get($url)->assertOk()->assertSee('Non satisfaisant');
    $this->actingAs($this->partnerUser)->get($url)->assertOk()->assertDontSee('Non satisfaisant');
});

it('marks and filters dossiers for the organisation without changing their CRM status', function () {
    $list = fn (array $filters = []) => route('client.dossiers', $filters);
    $mark = route('client.dossiers.processing', $this->report);
    $this->actingAs($this->delegateUser)->get($list())->assertOk()->assertSee('data-portal-dossier-processing', false)
        ->assertSee('À traiter');
    $this->assertDatabaseCount('portal_dossier_processing', 0);
    $this->putJson($mark, ['processed' => true])->assertOk()->assertJsonPath('processed', true);
    $this->putJson($mark, ['processed' => true])->assertOk();
    $reportList = $list(['status' => 'report']);
    $this->from($reportList)->post($mark, ['_method' => 'PUT', 'processed' => '1'])->assertRedirect($reportList);
    $this->assertDatabaseCount('portal_dossier_processing', 1);
    $this->assertDatabaseHas('dossier_operations', ['dossier_id' => $this->report->id, 'legacy_status' => 'RAPPORT GENIUS']);

    $this->actingAs(($this->account)($this->delegate))->get($list(['status' => 'report', 'processing' => 'processed']))->assertOk()
        ->assertViewHas('dossiers', fn ($dossiers) => $dossiers->total() === 1 && $dossiers->first()->id === $this->report->id && $dossiers->first()->portal_processed_at !== null);
    $this->get($list(['processing' => 'pending']))->assertOk()
        ->assertViewHas('dossiers', fn ($dossiers) => $dossiers->total() === 1 && $dossiers->first()->id === $this->pending->id);
    $this->get($list(['status' => 'pending', 'processing' => 'processed']))->assertOk()->assertDontSee('data-portal-dossier-processing', false)
        ->assertDontSee('name="processing"', false)->assertSee('Inspection fictive');

    $this->actingAs($this->partnerUser)->get($list(['status' => 'report', 'processing' => 'pending']))->assertOk()
        ->assertViewHas('dossiers', fn ($dossiers) => $dossiers->total() === 1 && $dossiers->first()->portal_processed_at === null);
    $this->putJson($mark, ['processed' => false])->assertOk();
    $this->assertDatabaseHas('portal_dossier_processing', ['organisation_id' => $this->delegate->id, 'dossier_id' => $this->report->id]);
    $this->putJson($mark, ['processed' => true])->assertOk();
    $this->actingAs($this->delegateUser)->putJson($mark, ['processed' => false])->assertOk()->assertJsonPath('processed', false);
    $this->assertDatabaseMissing('portal_dossier_processing', ['organisation_id' => $this->delegate->id, 'dossier_id' => $this->report->id]);
    $this->assertDatabaseHas('portal_dossier_processing', ['organisation_id' => $this->partner->id, 'dossier_id' => $this->report->id]);
});

it('forbids processing changes outside the portal, the assignment or permitted categories', function () {
    $mark = route('client.dossiers.processing', $this->report);
    $this->actingAs($this->admin)->putJson($mark, ['processed' => true])->assertForbidden();
    $this->actingAs($this->delegateUser)->putJson($mark, ['processed' => 'unknown'])->assertUnprocessable();
    $private = ($this->makeDossier)('Dossier hors périmètre', 'RAPPORT GENIUS', ['delegataire_id' => null]);
    $this->putJson(route('client.dossiers.processing', $private), ['processed' => true])->assertForbidden();
    $this->delegate->update(['portal_categories' => ['pending']]);
    $this->actingAs(($this->account)($this->delegate))->putJson($mark, ['processed' => true])->assertForbidden();
    $this->assertDatabaseCount('portal_dossier_processing', 0);
});

it('shows and filters column N for delegates in the dossier table and in their lot', function () {
    $lot = Lot::create(['name' => 'Lot visible', 'type' => Lot::TYPE_FULL_CONTROL, 'created_by' => $this->admin->id,
        'delegataire_id' => $this->delegate->id]);
    $operation = $this->pending->operations()->sole();
    $lot->appointments()->create(['customer_name' => 'Ligne installée', 'installer_name' => 'Installateur 100% Local'])
        ->forceFill(['dossier_operation_id' => $operation->id])->save();
    $reportOperation = $this->report->operations()->sole();
    $technician = User::factory()->create(['role' => 2, 'admin' => false]);
    $appointment = Appointment::forceCreate(['dossier_operation_id' => $reportOperation->id, 'service_id' => $reportOperation->service_id,
        'technician_id' => $technician->id, 'customer_first_name' => 'Test', 'customer_last_name' => 'Bénéficiaire fictif',
        'customer_phone' => '', 'address' => 'Rue de test', 'latitude' => 48.8, 'longitude' => 2.3,
        'starts_at' => '2026-11-25 10:00:00', 'ends_at' => '2026-11-25 10:30:00', 'duration_minutes' => 30, 'created_by' => $this->admin->id]);
    $foreignLot = Lot::create(['name' => 'Autre lot', 'type' => Lot::TYPE_FULL_CONTROL, 'created_by' => $this->admin->id,
        'delegataire_id' => $this->partner->id]);
    $foreignLot->appointments()->create(['customer_name' => 'Ligne privée', 'installer_name' => 'Installateur privé', 'appointment_id' => $appointment->id]);
    $this->actingAs($this->delegateUser)->get(route('client.dossiers'))->assertOk()
        ->assertSee('Installateur 100% Local')->assertSee('Atelier Solo')->assertDontSee('Installateur privé');
    $this->get(route('client.dossiers', ['professional' => '%']))->assertOk()
        ->assertViewHas('dossiers', fn ($dossiers) => $dossiers->total() === 1 && $dossiers->first()->id === $this->pending->id);
    $this->get(route('client.dossiers', ['status' => 'report', 'professional' => 'Solo']))->assertOk()->assertSee('Atelier Solo')
        ->assertViewHas('dossiers', fn ($dossiers) => $dossiers->total() === 1 && $dossiers->first()->id === $this->report->id);
    $this->get(route('client.lots.show', [$lot, 'professional' => '100%']))->assertOk()->assertSee('Installateur 100% Local')
        ->assertViewHas('rows', fn ($rows) => $rows->total() === 1);
    $this->get(route('client.lots.show', [$lot, 'professional' => 'privé']))->assertOk()->assertViewHas('rows', fn ($rows) => $rows->isEmpty());

    $this->actingAs($this->partnerUser)->get(route('client.dossiers', ['professional' => 'privé']))->assertOk()
        ->assertDontSee('data-client-professional', false)->assertDontSee('name="professional"', false)
        ->assertViewHas('dossiers', fn ($dossiers) => $dossiers->total() === 2);
    $this->get(route('client.lots.show', [$foreignLot, 'professional' => 'absent']))->assertOk()
        ->assertDontSee('Installateur privé')->assertDontSee('name="professional"', false)
        ->assertViewHas('rows', fn ($rows) => $rows->total() === 1);

    $lot->appointments()->create(['customer_name' => 'Ancienne ligne importée', 'installer_name' => 'Professionnel historique',
        'appointment_id' => $appointment->id]);
    $this->actingAs($this->delegateUser)->get(route('client.dossiers', ['professional' => 'historique']))->assertOk()
        ->assertSee('Professionnel historique')->assertDontSee('Installateur privé')
        ->assertViewHas('dossiers', fn ($dossiers) => $dossiers->total() === 1 && $dossiers->first()->id === $this->report->id);
});
