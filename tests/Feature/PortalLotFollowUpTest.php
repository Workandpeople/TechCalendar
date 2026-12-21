<?php

use App\Models\Appointment;
use App\Models\ExternalDelegataire;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\LotAppointmentRequest;
use App\Models\Service;
use App\Models\User;
use App\Services\Crm\ClientAccess;
use App\Services\Crm\LotDossiers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    $this->travelTo(now()->setDate(2026, 12, 9)->setTime(12, 0));
    Mail::fake();
    Queue::fake();
    Storage::fake('local');
    $this->manager = User::factory()->create(['role' => 0]);
    $this->planner = User::factory()->create(['role' => 1]);
    $this->organisation = fn (string $kind, string $suffix) => ExternalDelegataire::create([
        'name' => 'Organisation '.$suffix, 'source' => 'native', 'external_id' => 'lot-test-'.$suffix, 'is_active' => true, 'kind' => $kind,
    ]);
    $this->external = fn (ExternalDelegataire $org) => User::factory()->create([
        'role' => User::ROLE_EXTERNAL, 'admin' => false, 'external_client_id' => $org->id,
        'portal_enabled' => true, 'portal_permissions' => ClientAccess::defaults($org->kind),
    ]);
    $this->org = ($this->organisation)('delegataire', 'principale');
    $this->delegate = ($this->external)($this->org);
    $this->service = Service::create(['name' => 'Contrôle test', 'type' => Service::TYPE_COFFRAC, 'average_duration_minutes' => 60]);
    $this->lot = Lot::create(['name' => 'Lot test suivi', 'type' => Lot::TYPE_SAMPLE_CONTROL, 'service_id' => $this->service->id,
        'delegataire_id' => $this->org->id, 'created_by' => $this->manager->id, 'sampling_percentage' => 20, 'physical_appointment_target_count' => 2]);
    $this->row = $this->lot->appointments()->create(['customer_name' => 'Bénéficiaire fictif', 'address' => '12 rue Test', 'postal_code' => '75012',
        'city' => 'Paris', 'status' => LotAppointment::STATUS_PENDING]);
    $this->operation = app(LotDossiers::class)->prepare($this->row);
    $this->operation->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
    $this->appointment = Appointment::forceCreate([
        'technician_id' => User::factory()->create(['role' => 2])->id, 'created_by' => $this->manager->id, 'service_id' => $this->service->id,
        'dossier_operation_id' => $this->operation->id, 'status' => Appointment::STATUS_SCHEDULED, 'customer_first_name' => 'Test',
        'customer_last_name' => 'Fictif', 'customer_phone' => '', 'address' => $this->row->address,
        'starts_at' => '2026-12-10 14:30:00', 'ends_at' => '2026-12-10 15:30:00', 'duration_minutes' => 60,
    ]);
    $this->row->update(['appointment_id' => $this->appointment->id, 'status' => LotAppointment::STATUS_PLACED]);
    $this->show = route('client.lots.show', $this->lot);
    $this->submit = route('client.lots.appointment-requests.store', $this->lot);
    $this->cancellation = ['kind' => 'cancellation', 'reason' => 'Le client est indisponible.', 'row_id' => $this->row->id,
        'appointment_id' => $this->appointment->id, 'starts_at' => $this->appointment->starts_at->toIso8601String()];
});

it('shows the progress, forecast and only the report shared for the visible operation', function () {
    $update = ['name' => $this->lot->name, 'type' => $this->lot->type, 'service_id' => $this->service->id,
        'sampling_percentage' => 20, 'expected_delivery_on' => '2026-12-22'];
    $this->actingAs($this->manager)->patch(route('manager.lots.update', $this->lot), $update)->assertSessionHasNoErrors();
    expect($this->lot->fresh()->expected_delivery_on->toDateString())->toBe('2026-12-22');

    $path = 'crm/dossiers/'.$this->operation->dossier_id.'/test.pdf';
    Storage::disk('local')->put($path, file_get_contents(__DIR__.'/../Fixtures/documents/preview.pdf'));
    $doc = $this->operation->dossier->documents()->create(['name' => 'Rapport test', 'path' => $path,
        'document_type' => 'report', 'mime_type' => 'application/pdf', 'size' => 256,
        'dossier_operation_id' => $this->operation->id, 'control_outcome' => 'unsatisfactory', 'inspected_on' => '2026-12-08',
        'client_visible' => true, 'delegataire_visible' => false]);
    $this->operation->forceFill(['report_document_id' => $doc->id, 'inspected_on' => '2026-12-08'])->save();

    $this->get(route('manager.lots.show', $this->lot))->assertOk()->assertSee(route('v2.documents.download', [$doc, 'preview' => 1]))
        ->assertSee('Visite : 08/12/2026')->assertSee('data-report-outcome="unsatisfactory"', false)->assertSee('(à valider)');
    $this->actingAs($this->delegate)->get(route('client.lots'))->assertOk()
        ->assertSee('Remise prévisionnelle : 22/12/2026')->assertSee('Taux cible des contrôles : 20,00 %')->assertSee('1 / 2');
    $this->get($this->show)->assertOk()->assertSee('10/12/2026 14:30')->assertSee('08/12/2026')
        ->assertSee('Demander l’annulation')->assertDontSee('Ouvrir le rapport')->assertDontSee('Non satisfaisant');
    $this->get(route('client.documents.download', [$doc, 'preview' => 1]))->assertNotFound();
    $doc->update(['delegataire_visible' => true]);
    $this->get($this->show)->assertOk()->assertSee(route('client.documents.download', [$doc, 'preview' => 1]))
        ->assertSee('Ouvrir le rapport')->assertSee('Non satisfaisant')->assertSee('data-report-outcome="unsatisfactory"', false);
    $this->get(route('client.documents.download', [$doc, 'preview' => 1]))->assertOk()->assertHeader('Content-Type', 'application/pdf');

    $this->delegate->forceFill(['portal_permissions' => [...ClientAccess::defaults('delegataire'), 'documents' => false]])->save();
    $this->get($this->show)->assertOk()->assertDontSee('Ouvrir le rapport');
});

it('lists a shared legacy report only when its operation is unambiguous', function () {
    Storage::disk('local')->put('collected/report.pdf', file_get_contents(__DIR__.'/../Fixtures/documents/preview.pdf'));
    Storage::disk('local')->put('manifest.list0', "report.pdf\0");
    config(['crm.collected_documents_root' => Storage::disk('local')->path('collected'),
        'crm.collected_documents_manifest' => Storage::disk('local')->path('manifest.list0')]);
    DB::table('legacy_records')->insert(['source_table' => 'dossier_document', 'source_id' => 30301,
        'dossier_id' => $this->operation->dossier_id, 'payload' => json_encode(['name' => 'Archive test', 'document_type' => 'report',
            'path' => 'report.pdf', 'is_private' => false, 'is_delegataire' => true, 'date_rdv' => '2026-12-06', 'status' => 'Satisfaisant'])]);

    $this->actingAs($this->delegate)->get($this->show)->assertOk()->assertSee('06/12/2026')
        ->assertSee(route('client.dossiers.archive', [$this->operation->dossier_id, 30301, 'preview' => 1]));
    $this->operation->dossier->operations()->forceCreate(['service_id' => $this->service->id, 'legacy_status' => 'CONTROLE RT']);
    $this->get($this->show)->assertOk()->assertDontSee('Ouvrir le rapport');
});

it('records and deduplicates both types of requests without changing the appointment or sending messages', function () {
    $back = $this->show.'#lot-appointment-requests';
    $this->actingAs($this->delegate)->post($this->submit, $this->cancellation)->assertRedirect($back);
    $this->post($this->submit, $this->cancellation)->assertRedirect($back);
    $this->post($this->submit, ['kind' => 'extra', 'reason' => 'Contrôle physique supplémentaire.'])->assertRedirect($back);
    $this->get($this->show)->assertOk()->assertSee('Annulation demandée')->assertSee('Une demande de RDV supplémentaire est déjà en attente.');
    expect(LotAppointmentRequest::count())->toBe(2)->and($this->appointment->fresh()->status)->toBe(Appointment::STATUS_SCHEDULED);
    $entry = LotAppointmentRequest::where('kind', 'cancellation')->sole();
    $inbox = route('planner.lot-appointment-requests');
    $review = route('planner.lot-appointment-requests.review', $entry);
    $this->get($inbox)->assertForbidden();
    $this->patch($review)->assertForbidden();
    $this->actingAs($this->planner)->get($inbox)->assertOk()->assertSee($this->cancellation['reason']);
    $this->patch($review)->assertRedirect($inbox);
    $this->get($inbox)->assertOk()->assertDontSee($this->cancellation['reason']);
    $this->get(route('planner.lot-appointment-requests', ['reviewed' => 1]))->assertOk()->assertSee($this->cancellation['reason']);
    $this->actingAs($this->delegate)->get($this->show)->assertOk()->assertSee('Traitée par le planning');
    expect($entry->fresh()->reviewed_by)->toBe($this->planner->id)->and($this->appointment->fresh()->status)->toBe(Appointment::STATUS_SCHEDULED);
    Mail::assertNothingOutgoing();
    Queue::assertNothingPushed();
});

it('does not accept stale appointments or receive requests from other organisations, clients or archived lots', function () {
    $this->appointment->update(['starts_at' => '2026-12-10 16:00:00']);
    $this->actingAs($this->delegate)->postJson($this->submit, $this->cancellation)->assertUnprocessable()->assertJsonValidationErrors('appointment_id');
    $this->actingAs(($this->external)(($this->organisation)('delegataire', 'autre')))
        ->postJson($this->submit, $this->cancellation)->assertNotFound();

    $client = ($this->organisation)('client', 'client');
    $this->lot->update(['delegataire_id' => $client->id]);
    $this->actingAs(($this->external)($client))->postJson($this->submit, ['kind' => 'extra', 'reason' => 'Test'])->assertForbidden();
    $this->lot->update(['delegataire_id' => $this->org->id, 'status' => Lot::STATUS_ARCHIVED]);
    $this->actingAs($this->delegate)->postJson($this->submit, ['kind' => 'extra', 'reason' => 'Test'])->assertForbidden();
    expect(LotAppointmentRequest::count())->toBe(0);
});

it('does not expose dates, reports or totals when the dossier category has been restricted', function () {
    $this->org->update(['portal_categories' => ['report', 'unknown']]);

    $this->actingAs($this->delegate)->get(route('client.lots'))->assertOk()->assertDontSee('Taux cible des contrôles');
    $this->get($this->show)->assertOk()->assertDontSee('10/12/2026 14:30')->assertDontSee('Bénéficiaire fictif')
        ->assertDontSee('Demander l’annulation');
    $this->postJson($this->submit, $this->cancellation)->assertNotFound();
});
