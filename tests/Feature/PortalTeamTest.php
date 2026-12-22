<?php

use App\Models\Dossier;
use App\Models\ExternalDelegataire;
use App\Models\Service;
use App\Models\User;
use App\Services\Crm\ClientAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    Storage::fake('local');
    Mail::fake();
    $this->org = ExternalDelegataire::create(['source' => 'native', 'external_id' => 'team',
        'kind' => 'delegataire', 'name' => 'Mandataire équipe', 'is_active' => true,
        'portal_categories' => ['pending', 'report', 'non_compliant']]);
    $this->clientOrg = ExternalDelegataire::create(['source' => 'native', 'external_id' => 'client',
        'kind' => 'client', 'name' => 'Installateur', 'is_active' => true, 'portal_categories' => ['report']]);
    $this->owner = User::factory()->create(['role' => User::ROLE_EXTERNAL, 'admin' => false,
        'external_client_id' => $this->org->id, 'portal_enabled' => true, 'must_change_password' => false,
        'portal_permissions' => [...ClientAccess::defaults('delegataire'), 'manage_team' => true,
            'edit_dossiers' => true, ClientAccess::DELEGATAIRE_UPLOAD => true]]);
    $this->client = User::factory()->create(['role' => User::ROLE_EXTERNAL, 'admin' => false,
        'external_client_id' => $this->clientOrg->id, 'portal_enabled' => true,
        'must_change_password' => false, 'portal_permissions' => ['documents' => true, 'manage_team' => true, 'edit_dossiers' => true]]);
    $this->grants = ['documents' => true, 'view_reports' => true];
    $this->member = User::factory()->create(['role' => User::ROLE_EXTERNAL, 'admin' => false,
        'external_client_id' => $this->org->id, 'portal_enabled' => true, 'must_change_password' => false,
        'portal_permissions' => $this->grants, 'portal_allowed_categories' => ['report'], 'portal_parent_id' => $this->owner->id]);
    $this->payload = ['first_name' => 'Lise', 'last_name' => 'Test', 'portal_enabled' => true,
        'categories' => ['report'], 'permissions' => $this->grants];
    $this->create = $this->payload + ['email' => 'Lise@example.test', 'password' => 'SecretTestPass12', 'password_confirmation' => 'SecretTestPass12'];
    $service = Service::create(['name' => 'Fiche Test', 'type' => Service::TYPE_COFFRAC, 'average_duration_minutes' => 60]);
    $this->case = function ($name, $state) use ($service) {
        $dossier = Dossier::create(['reference' => $name, 'company_name' => $name, 'address' => 'Rue Test', 'city' => 'Paris',
            'client_id' => $this->clientOrg->id, 'delegataire_id' => $this->org->id]);
        $dossier->operations()->forceCreate(['service_id' => $service->id, 'legacy_status' => $state]);

        return $dossier->fresh();
    };
    $this->report = ($this->case)('Inspection autorisée', 'RAPPORT GENIUS');
    $this->pending = ($this->case)('Inspection restreinte', 'PRISE DE RDV');
    $this->pdf = file_get_contents(__DIR__.'/../Fixtures/documents/preview.pdf');
    Storage::disk('local')->put('report.pdf', $this->pdf);
    $this->document = $this->report->documents()->create(['name' => 'Résultat partagé', 'path' => 'report.pdf',
        'document_type' => 'report', 'mime_type' => 'application/pdf', 'size' => strlen($this->pdf),
        'dossier_operation_id' => $this->report->operations()->sole()->id, 'control_outcome' => 'satisfactory',
        'client_visible' => true, 'delegataire_visible' => true]);
});

it('shows shared conclusions for both audiences in report, all and detail without sharing a private verdict', function () {
    foreach ([$this->client, $this->owner] as $actor) {
        foreach (['satisfactory' => 'Satisfaisant', 'unsatisfactory' => 'Non satisfaisant'] as $value => $label) {
            $this->document->update(['control_outcome' => $value]);
            foreach ([route('client.dossiers', ['status' => 'report']), route('client.dossiers'), route('client.dossiers.show', $this->report)] as $url) {
                $this->actingAs($actor)->get($url)->assertOk()->assertSee($label)->assertSee('data-report-outcome="'.$value.'"', false);
            }
        }
    }
    $this->report->operations()->sole()->forceFill(['report_document_id' => $this->document->id, 'control_outcome' => 'unsatisfactory'])->save();
    $this->document->update(['client_visible' => false, 'delegataire_visible' => false]);
    foreach ([$this->client, $this->owner] as $actor) {
        $this->actingAs($actor)->get(route('client.dossiers'))->assertOk()->assertDontSee('Non satisfaisant');
    }
});

it('does not infer an archived conclusion by hiding a second operation with a service filter', function () {
    DB::table('legacy_records')->insert(['source_table' => 'dossier_document', 'source_id' => 80,
        'dossier_id' => $this->pending->id, 'payload' => json_encode(['document_type' => 'report',
            'is_private' => false, 'is_delegataire' => true, 'status' => 'NS'])]);
    $operation = $this->pending->operations()->sole();
    $operation->forceFill(['legacy_status' => 'RAPPORT GENIUS'])->save();
    $url = route('client.dossiers', ['status' => 'report', 'service_ids' => [$operation->service_id]]);
    $this->actingAs($this->member)->get($url)->assertOk()->assertSee('Non satisfaisant');
    $second = Service::create(['name' => 'Autre fiche', 'type' => Service::TYPE_COFFRAC, 'average_duration_minutes' => 30]);
    $this->pending->operations()->forceCreate(['service_id' => $second->id, 'legacy_status' => 'RAPPORT GENIUS']);
    $this->get($url)->assertOk()->assertSee('Inspection restreinte')->assertDontSee('Non satisfaisant');
});

it('creates an independent temporary login and keeps the main directory scoped to the organisation', function () {
    $this->actingAs($this->owner)->get(route('client.team.index'))->assertOk()->assertSee($this->member->email);
    $this->get(route('client.team.create'))->assertOk()->assertSee('Prise de RDV')->assertDontSee('permissions[manage_team]', false);
    $this->post(route('client.team.store'), $this->create)->assertSessionHasNoErrors()->assertRedirect(route('client.team.index'));
    $user = User::whereEmail('lise@example.test')->sole();
    expect($user->role)->toBe(User::ROLE_EXTERNAL)->and($user->admin)->toBeFalse()
        ->and($user->portal_parent_id)->toBe($this->owner->id)->and($user->external_client_id)->toBe($this->org->id)
        ->and($user->must_change_password)->toBeTrue()->and(Hash::check($this->create['password'], $user->password))->toBeTrue();
    $this->get(route('client.team.edit', $user))->assertOk()->assertSee('Lise');
    $this->actingAs($user)->get(route('client.dossiers'))->assertRedirect(route('profile'));
    $admin = User::factory()->create(['admin' => true, 'role' => 0, 'must_change_password' => false]);
    $this->actingAs($admin)->get(route('manager.clients.edit', $this->org))->assertOk()
        ->assertSee($this->owner->email)->assertDontSee($user->email)->assertSee('Gérer les accès des collaborateurs');
    Mail::assertNothingSent();
});

it('blocks non-managers, nested delegation and changes to other primary accounts or their members', function () {
    $other = $this->owner->replicate();
    $other->email = 'other@example.test';
    $other->save();
    foreach ([$this->member, $this->client] as $actor) {
        $this->actingAs($actor)->get(route('client.team.index'))->assertForbidden();
        $this->post(route('client.team.store'), $this->create)->assertForbidden();
    }
    $this->actingAs($other)->get(route('client.team.index'))->assertOk()->assertDontSee($this->member->email);
    foreach ([$this->owner, $this->member, $this->client] as $target) {
        $this->get(route('client.team.edit', $target))->assertNotFound();
        $this->put(route('client.team.update', $target), $this->payload)->assertNotFound();
    }
    $this->actingAs($this->owner);
    foreach ([['permissions' => ['manage_team' => true]], ['permissions' => ['add_comments' => true]],
        ['permissions' => ['download_reports' => true]], ['categories' => ['visited']], ['categories' => []],
        ['external_client_id' => $this->clientOrg->id], ['admin' => true], ['role' => 0]] as $override) {
        $this->postJson(route('client.team.store'), $override + $this->create)->assertUnprocessable();
    }
    $this->assertDatabaseMissing('users', ['email' => 'lise@example.test']);
});

it('restricts categories and all side effects on a read-only account, including direct routes', function () {
    $this->actingAs($this->member)->get(route('client.dossiers'))->assertOk()->assertSee('Inspection autorisée')
        ->assertDontSee('Inspection restreinte')->assertDontSee('Mon équipe')->assertDontSee('data-report-exports', false);
    $this->get(route('client.dossiers', ['status' => 'pending']))->assertForbidden();
    $this->get(route('client.dossiers.show', $this->pending))->assertForbidden();
    $this->get(route('client.lots'))->assertForbidden();
    $this->put(route('client.dossiers.processing', $this->report), ['processed' => true])->assertForbidden();
    $this->put(route('client.dossiers.update', $this->report), [])->assertForbidden();
    $this->post(route('client.dossiers.comments', $this->report), ['body' => 'Test'])->assertForbidden();
    $this->post(route('client.dossiers.recontrol', [$this->report, $this->report->operations()->sole()]), ['version' => 1])->assertForbidden();
    $this->post(route('client.dossiers.upload', $this->report), ['name' => 'Photo',
        'document' => UploadedFile::fake()->createWithContent('test.pdf', $this->pdf)])->assertForbidden();
});

it('only displays an untyped historical verdict on its own shared file to users with report access', function () {
    DB::table('legacy_records')->insert(['source_table' => 'dossier_document', 'source_id' => 71,
        'dossier_id' => $this->report->id, 'payload' => json_encode(['name' => 'Ancienne pièce', 'is_private' => false,
            'is_delegataire' => true, 'status' => 'NV'])]);
    $url = route('client.dossiers.show', $this->report);
    $badge = 'data-report-outcome="unverifiable"';
    foreach ([$this->client, $this->owner, $this->member] as $actor) {
        $this->actingAs($actor)->get($url)->assertOk()->assertSee('Ancienne pièce')->assertSee($badge, false);
        $this->get(route('client.dossiers'))->assertOk()->assertDontSee($badge, false);
    }
    $this->member->forceFill(['portal_permissions' => ['documents' => true]])->save();
    $this->get($url)->assertOk()->assertSee('Ancienne pièce')->assertDontSee($badge, false);
});

it('enforces preview and download separately on native reports, archives and ZIP', function () {
    Storage::disk('local')->put('collected/test.pdf', $this->pdf);
    Storage::disk('local')->put('manifest.list0', "test.pdf\0");
    config(['crm.collected_documents_root' => Storage::disk('local')->path('collected'),
        'crm.collected_documents_manifest' => Storage::disk('local')->path('manifest.list0')]);
    DB::table('legacy_records')->insert(['source_table' => 'dossier_document', 'source_id' => 70,
        'dossier_id' => $this->report->id, 'payload' => json_encode(['name' => 'Rapport historique', 'document_type' => 'report',
            'path' => 'test.pdf', 'is_private' => false, 'is_delegataire' => true, 'control_outcome' => 'NS'])]);
    $urls = [route('client.documents.download', $this->document), route('client.dossiers.archive', [$this->report, 70])];
    $this->actingAs($this->member)->get(route('client.dossiers.show', $this->report))->assertOk()
        ->assertSee('data-report-outcome="satisfactory"', false)->assertSee('data-report-outcome="unsatisfactory"', false)
        ->assertSee('data-document-preview-only', false)->assertDontSee('data-document-download=', false);
    foreach ($urls as $url) {
        $this->get($url.'?preview=1')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($url)->assertForbidden();
    }
    $this->get(route('client.report-exports.index'))->assertForbidden();
    $this->member->forceFill(['portal_permissions' => ['documents' => true]])->save();
    $this->get(route('client.dossiers.show', $this->report))->assertOk()->assertDontSee('Rapport historique')
        ->assertDontSee('Résultat partagé')->assertDontSee('Satisfaisant')->assertDontSee('data-report-outcome=', false);
    $this->get(route('client.dossiers'))->assertOk()->assertDontSee('data-report-outcome=', false);
    foreach ($urls as $url) {
        $this->get($url.'?preview=1')->assertNotFound();
    }
    $this->member->forceFill(['portal_permissions' => $this->grants + ['download_reports' => true]])->save();
    foreach ($urls as $url) {
        $this->get($url)->assertOk()->assertDownload();
    }
    $this->get(route('client.report-exports.index'))->assertOk();
});

it('applies parent restrictions on the next request and suspends the whole branch on revocation', function () {
    $this->owner->forceFill(['portal_permissions' => ['manage_team' => true, 'documents' => false]])->save();
    $this->actingAs($this->owner)->get(route('client.team.edit', $this->member))->assertOk()
        ->assertDontSee('permissions[view_reports]', false);
    $this->putJson(route('client.team.update', $this->member), $this->payload)->assertJsonValidationErrors('permissions');
    $this->actingAs($this->member->fresh())->get(route('client.dossiers'))->assertOk()->assertDontSee('Satisfaisant');
    $this->get(route('client.documents.download', [$this->document, 'preview' => 1]))->assertNotFound();
    $this->org->update(['portal_categories' => ['pending']]);
    $this->actingAs($this->member->fresh())->get(route('client.dossiers.show', $this->report))->assertForbidden();
    $this->owner->forceFill(['portal_permissions' => ['manage_team' => false]])->save();
    $this->actingAs($this->member->fresh())->get(route('client.dossiers'))->assertForbidden();
});

it('allows scoped corrections and uploads, records their author, protects concurrent changes and revokes sessions', function () {
    $payload = $this->payload;
    $payload['permissions'] += ['edit_dossiers' => true, ClientAccess::DELEGATAIRE_UPLOAD => true];
    $update = route('client.team.update', $this->member);
    $this->actingAs($this->owner)->put($update, $payload)->assertSessionHasNoErrors()->assertRedirect();
    $this->actingAs($this->member->fresh())->get(route('client.dossiers.show', $this->report))->assertOk()->assertSee('Corriger le dossier');
    $edit = ['version' => 1, 'company_name' => 'Nouvelle société', 'legacy_reference' => 'DOS000123',
        'reference' => 'Interdit', 'delegataire_id' => null, 'address' => 'Interdite'];
    $this->put(route('client.dossiers.update', $this->pending), $edit)->assertForbidden();
    $this->put(route('client.dossiers.update', $this->report), $edit)->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseHas('dossiers', ['id' => $this->report->id, 'version' => 2, 'reference' => 'Inspection autorisée',
        'company_name' => 'Nouvelle société', 'legacy_reference' => 'DOS000123', 'address' => 'Rue Test', 'delegataire_id' => $this->org->id]);
    expect($this->report->activities()->where('kind', 'updated')->sole()->authorLabel())->toBe($this->org->name);
    $this->putJson(route('client.dossiers.update', $this->report), $edit)->assertJsonValidationErrors('version');
    $this->post(route('client.dossiers.upload', $this->report), ['name' => 'Pièce jointe',
        'document' => UploadedFile::fake()->createWithContent('test.pdf', $this->pdf)])->assertRedirect();
    $this->assertDatabaseHas('dossier_documents', ['author_id' => $this->member->id, 'delegataire_visible' => true, 'client_visible' => false]);
    $attachment = $this->report->documents()->where('author_id', $this->member->id)->sole();
    $this->deleteJson(route('client.documents.destroy', $attachment))->assertForbidden();
    expect($attachment->fresh()->trashed())->toBeFalse();
    DB::table('sessions')->insert(['id' => 'test-member', 'user_id' => $this->member->id, 'payload' => '', 'last_activity' => time()]);
    $this->actingAs($this->owner)->put($update, ['portal_enabled' => false] + $payload)->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseMissing('sessions', ['id' => 'test-member']);
    $this->actingAs($this->member->fresh())->get(route('client.dossiers'))->assertForbidden();
});
