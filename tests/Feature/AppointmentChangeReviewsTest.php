<?php

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\Service;
use App\Models\User;
use App\Services\Crm\AppointmentChangeReviews;
use App\Services\Crm\DossierStatusCatalog;
use App\Services\Crm\DossierWorkflow;
use App\Services\SidebarNotifications;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    Http::preventStrayRequests();
    Mail::fake();
    Queue::fake();
    $this->planner = User::factory()->create(['role' => 1, 'admin' => false]);
    $this->tech = User::factory()->create(['role' => 2, 'admin' => false, 'last_name' => 'TECH DEMO']);
    $service = Service::create(['type' => 'COFFRAC', 'name' => 'BAT EQ DEMO', 'average_duration_minutes' => 60]);
    $this->dossier = Dossier::create(['reference' => 'CHANGE-DEMO', 'company_name' => 'Société DEMO', 'legacy_lot_name' => 'LOT DEMO',
        'address' => 'Adresse fictive', 'city' => 'Paris', 'postal_code' => '75001']);
    $operation = $this->dossier->operations()->create(['service_id' => $service->id]);
    $this->operation = $operation;
    $this->appointment = Appointment::forceCreate(['service_id' => $service->id, 'technician_id' => $this->tech->id,
        'dossier_operation_id' => $operation->id, 'created_by' => $this->planner->id, 'external_source' => 'native',
        'customer_last_name' => 'DEMO', 'customer_first_name' => '', 'customer_phone' => '', 'address' => 'Adresse fictive',
        'starts_at' => '2026-11-24 10:00', 'ends_at' => '2026-11-24 11:00', 'duration_minutes' => 60, 'status' => 'scheduled']);
    $this->actingAs($this->planner);
    $this->state = fn () => app(AppointmentChangeReviews::class)->stateFingerprint($this->appointment->fresh());
    $this->change = function (string $time = '12:00') {
        $this->appointment->refresh()->update(['starts_at' => '2026-11-24 '.$time, 'ends_at' => Carbon::parse('2026-11-24 '.$time)->addHour()]);
    };
});

afterEach(function () {
    Http::assertNothingSent();
    Mail::assertNothingOutgoing();
    Queue::assertNothingPushed();
});

it('does not flag initial placement comments GPS corrections or no-op saves', function () {
    expect($this->appointment->fresh()->global_plus_review_pending)->toBeFalse();
    $this->appointment->update(['comment' => 'Note interne', 'latitude' => 48.8, 'longitude' => 2.3]);
    $this->appointment->save();
    expect($this->appointment->fresh()->global_plus_review_version)->toBe(0);
    $this->get(route('planner.appointment-changes'))->assertOk()->assertSee('Aucun changement');
});

it('coalesces pending changes while keeping the first before and the latest after', function () {
    ($this->change)();
    ($this->change)('14:00');
    $review = $this->appointment->fresh();
    expect($review->global_plus_review_version)->toBe(2)->and($review->global_plus_review_pending)->toBeTrue()
        ->and($review->global_plus_review['before']['starts_at'])->toContain('10:00')
        ->and($review->global_plus_review['after']['starts_at'])->toContain('14:00');
    $this->get(route('planner.appointment-changes'))->assertOk()->assertSee('LOT DEMO')->assertSee('Société DEMO')->assertSee('V2');
    expect(app(SidebarNotifications::class)->forUser($this->planner)['appointment_changes'])->toBe(1);
    $this->get(route('v2.dossiers.show', $this->dossier))->assertOk()->assertSee('À reporter sur Global+');
    expect($review->toArray())->not->toHaveKeys(['global_plus_review', 'global_plus_review_pending', 'global_plus_review_version']);
});

it('requires an explicit current-version acknowledgement and rearms after a later technician change', function () {
    $poll = fn () => $this->getJson(route('planner.incidents.counts'), ['X-Planning-Count-Mode' => 'poll'])->assertOk();
    $poll()->assertJsonPath('appointment_changes.pending', 0);
    ($this->change)();
    $poll()->assertJsonPath('appointment_changes.pending', 1);
    $url = route('planner.appointment-changes.update', $this->appointment->id);
    $beforeAck = $this->appointment->fresh()->updated_at->toIso8601String();
    $this->travel(2)->seconds();
    $this->patch($url, ['state' => ($this->state)(), 'version' => 1])->assertSessionHasErrors('confirmed');
    $this->patch($url, ['state' => ($this->state)(), 'version' => 1, 'confirmed' => 1])->assertRedirect();
    $poll()->assertJsonPath('appointment_changes.pending', 0);
    expect($this->appointment->fresh()->global_plus_review_pending)->toBeFalse()
        ->and($this->appointment->fresh()->updated_at->toIso8601String())->toBe($beforeAck)
        ->and($this->dossier->activities()->where('kind', 'global_plus_change_acknowledged')->count())->toBe(1);
    $this->patch($url, ['state' => ($this->state)(), 'version' => 1, 'confirmed' => 1])->assertRedirect();
    expect($this->dossier->activities()->where('kind', 'global_plus_change_acknowledged')->count())->toBe(1);
    $other = User::factory()->create(['role' => 2, 'admin' => false]);
    $this->appointment->refresh()->update(['technician_id' => $other->id]);
    expect($this->appointment->fresh()->global_plus_review_version)->toBe(2)
        ->and($this->appointment->fresh()->global_plus_review_pending)->toBeTrue()
        ->and($this->appointment->fresh()->global_plus_review['before']['starts_at'])->toContain('12:00')
        ->and($this->appointment->fresh()->global_plus_review['after']['technician_id'])->toBe($other->id);
    $this->patch($url, ['state' => ($this->state)(), 'version' => 1, 'confirmed' => 1])->assertSessionHasErrors('version');
    expect($this->appointment->fresh()->global_plus_review_pending)->toBeTrue();
});

it('uses the new technician name even when the old relation was already loaded before editing', function () {
    $new = User::factory()->create(['role' => 2, 'admin' => false, 'last_name' => 'NEW TECHNICIAN']);
    $this->appointment->load('technician')->update(['technician_id' => $new->id]);
    $review = $this->appointment->fresh()->global_plus_review;
    expect($review['before']['technician'])->toBe($this->tech->full_name)
        ->and($review['after']['technician'])->toBe($new->full_name);
});

it('counts the same pending withdrawn visits that appear in the shared queue and filters lot names literally', function () {
    ($this->change)();
    $this->appointment->delete();
    $this->getJson(route('planner.incidents.counts'))->assertOk()->assertJsonPath('appointment_changes.pending', 1)
        ->assertJsonPath('appointment_changes.revision', 1);
    $this->get(route('planner.appointment-changes', ['q' => 'LOT DEMO']))->assertOk()->assertSee('Société DEMO');
    $this->get(route('planner.appointment-changes', ['q' => '%']))->assertOk()->assertSee('Aucun changement');
});

it('rolls review metadata back together with the appointment and retains unrelated external proof', function () {
    $this->appointment->update(['external_payload' => ['proof' => 'keep']]);
    DB::beginTransaction();
    ($this->change)();
    DB::rollBack();
    expect($this->appointment->fresh()->global_plus_review_version)->toBe(0)
        ->and($this->appointment->fresh()->starts_at->format('H:i'))->toBe('10:00');
    ($this->change)();
    expect($this->appointment->fresh()->external_payload)->toBe(['proof' => 'keep']);
});

it('keeps shared review acknowledgement private and visible in the completed view', function () {
    ($this->change)();
    $colleague = User::factory()->create(['role' => 1, 'admin' => false]);
    $this->actingAs($colleague)->patch(route('planner.appointment-changes.update', $this->appointment->id), ['state' => ($this->state)(), 'version' => 1, 'confirmed' => 1])->assertRedirect();
    $audit = $this->dossier->activities()->where('kind', 'global_plus_change_acknowledged')->sole();
    expect($audit->author_id)->toBe($colleague->id)->and($audit->client_visible)->toBeFalse()->and($audit->delegataire_visible)->toBeFalse();
    $this->get(route('planner.appointment-changes', ['status' => 'done']))->assertOk()->assertSee('Report confirmé');
    expect(app(SidebarNotifications::class)->forUser($this->planner)['appointment_changes'])->toBe(0);
});

it('does not create reviews from external imports or MAR observations', function () {
    $this->appointment->update(['external_source' => 'mymar']);
    ($this->change)();
    expect($this->appointment->fresh()->global_plus_review_version)->toBe(0);
    $this->appointment->update(['external_source' => 'native']);
    auth()->forgetGuards();
    ($this->change)('15:00');
    expect($this->appointment->fresh()->global_plus_review_version)->toBe(0);
});

it('denies technicians and external accounts access to reviews and acknowledgement', function (int $role) {
    ($this->change)();
    $user = User::factory()->create(['role' => $role, 'admin' => false]);
    $this->actingAs($user)->get(route('planner.appointment-changes'))->assertForbidden();
    $this->actingAs($user)->patch(route('planner.appointment-changes.update', $this->appointment->id), ['state' => ($this->state)(), 'version' => 1, 'confirmed' => 1])->assertForbidden();
    expect($this->appointment->fresh()->global_plus_review_pending)->toBeTrue();
})->with([2, 3, 4]);

it('flags business status changes without touching the visit or sending additional notifications', function (string $status) {
    $this->operation->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
    $before = $this->appointment->fresh()->getAttributes();
    $this->travel(1)->minutes();
    $poll = ['X-Planning-Count-Mode' => 'poll'];
    $this->getJson(route('planner.incidents.counts'), $poll)->assertOk()->assertJsonPath('appointment_changes.pending', 0);
    app(DossierWorkflow::class)->changeStatus($this->planner, $this->dossier, $this->operation, ['version' => 1, 'status' => $status]);
    $appointment = $this->appointment->fresh();
    expect(Arr::except($appointment->getAttributes(), ['global_plus_review', 'global_plus_review_version', 'global_plus_review_pending']))->toBe(
        Arr::except($before, ['global_plus_review', 'global_plus_review_version', 'global_plus_review_pending']))
        ->and($appointment->global_plus_review_version)->toBe(1)
        ->and($appointment->global_plus_review_pending)->toBeTrue()
        ->and($appointment->global_plus_review['before']['operation_status'])->toBe('RDV ATTENTE VISITE')
        ->and($appointment->global_plus_review['after']['operation_status'])->toBe(DossierStatusCatalog::STATUSES[$status]['values'][0]);
    $this->getJson(route('planner.incidents.counts'), $poll)->assertOk()->assertJsonPath('appointment_changes.pending', 1);
    $this->get(route('planner.appointment-changes'))->assertOk()->assertSee('État de la prestation')
        ->assertSee('RDV en attente de visite')->assertSee(DossierStatusCatalog::STATUSES[$status]['label']);
})->with(['problem', 'cancelled']);

it('ignores problem or cancellation when the previous business state was not awaiting visit', function (string $status) {
    app(DossierWorkflow::class)->changeStatus($this->planner, $this->dossier, $this->operation, ['version' => 1, 'status' => $status]);
    expect($this->appointment->fresh()->global_plus_review_pending)->toBeFalse();
})->with(['problem', 'cancelled']);

it('coalesces status and scheduling changes and rearms after a confirmed status', function () {
    $this->operation->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
    ($this->change)();
    app(DossierWorkflow::class)->changeStatus($this->planner, $this->dossier, $this->operation, ['version' => 1, 'status' => 'problem']);
    $this->appointment->refresh()->update(['status' => Appointment::STATUS_PROBLEM]);
    $appointment = $this->appointment->fresh();
    expect($appointment->global_plus_review_version)->toBe(2)
        ->and($appointment->global_plus_review['before']['starts_at'])->toContain('10:00')
        ->and($appointment->global_plus_review['before']['operation_status'])->toBe('RDV ATTENTE VISITE')
        ->and($appointment->global_plus_review['before']['appointment_status'])->toBe('scheduled')
        ->and($appointment->global_plus_review['after']['starts_at'])->toContain('12:00')
        ->and($appointment->global_plus_review['after']['operation_status'])->toBe('Problème rendez- vous')
        ->and($appointment->global_plus_review['after']['appointment_status'])->toBe('problem')
        ->and(app(AppointmentChangeReviews::class)->counts($this->planner)['pending'])->toBe(1);
    $url = route('planner.appointment-changes.update', $appointment->id);
    $this->patch($url, ['state' => ($this->state)(), 'version' => 1, 'confirmed' => 1])->assertSessionHasErrors('version');
    $this->patch($url, ['state' => ($this->state)(), 'version' => 2, 'confirmed' => 1])->assertSessionHasNoErrors();
    app(DossierWorkflow::class)->changeStatus($this->planner, $this->dossier->fresh(), $this->operation, ['version' => 2, 'status' => 'cancelled']);
    $appointment->refresh();
    expect($appointment->global_plus_review_version)->toBe(2)->and($appointment->global_plus_review_pending)->toBeFalse();
});

it('ignores internal appointment statuses without the required business transition', function (string $status) {
    $this->appointment->update(['status' => $status]);
    expect($this->appointment->fresh()->global_plus_review_version)->toBe(0);
})->with(['problem', 'cancelled']);

it('only flags the affected prestation and its current visit rather than historical visits', function () {
    $historical = $this->appointment->replicate();
    $historical->forceFill(['status' => 'problem', 'starts_at' => '2027-01-01 10:00'])->save();
    $otherOperation = $this->dossier->operations()->create(['service_id' => $this->operation->service_id]);
    $other = $this->appointment->replicate();
    $other->forceFill(['dossier_operation_id' => $otherOperation->id])->save();
    $this->operation->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
    app(DossierWorkflow::class)->changeStatus($this->planner, $this->dossier, $this->operation, ['version' => 1, 'status' => 'cancelled']);
    expect($this->appointment->fresh()->global_plus_review_pending)->toBeTrue()
        ->and($historical->fresh()->global_plus_review_pending)->toBeFalse()
        ->and($other->fresh()->global_plus_review_pending)->toBeFalse();
});

it('ignores equivalent statuses repeated saves comments and prestations without appointments', function () {
    $this->operation->forceFill(['legacy_status' => 'Problème rendez- vous'])->save();
    app(DossierWorkflow::class)->changeStatus($this->planner, $this->dossier, $this->operation, ['version' => 1, 'status' => 'problem']);
    $this->dossier->activities()->create(['author_id' => $this->planner->id, 'kind' => 'comment', 'body' => 'Note']);
    $other = $this->dossier->operations()->create(['service_id' => $this->operation->service_id]);
    $other->forceFill(['legacy_status' => 'PRISE DE RDV'])->save();
    app(DossierWorkflow::class)->changeStatus($this->planner, $this->dossier->fresh(), $other, ['version' => 1, 'status' => 'cancelled']);
    expect($this->appointment->fresh()->global_plus_review_version)->toBe(0);
});

it('rolls back the status activity and its review together', function () {
    $this->operation->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
    DB::beginTransaction();
    app(DossierWorkflow::class)->changeStatus($this->planner, $this->dossier, $this->operation, ['version' => 1, 'status' => 'cancelled']);
    expect($this->appointment->fresh()->global_plus_review_pending)->toBeTrue();
    DB::rollBack();
    expect($this->appointment->fresh()->global_plus_review_version)->toBe(0)
        ->and($this->operation->fresh()->legacy_status)->toBe('RDV ATTENTE VISITE')
        ->and($this->dossier->activities()->count())->toBe(0);
});

it('flags initial placement and keeps the final status of a later reviewed replacement', function () {
    $record = function (string $previous) {
        $this->operation->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
        $this->dossier->activities()->create(['author_id' => $this->planner->id, 'kind' => 'appointment_linked', 'body' => 'Placement de test',
            'changed_fields' => ['operation_id' => $this->operation->id, 'appointment_id' => $this->appointment->id,
                'previous_status' => $previous, 'status' => 'RDV ATTENTE VISITE']]);
    };
    $record('PRISE DE RDV');
    expect($this->appointment->fresh()->global_plus_review_version)->toBe(1)
        ->and($this->appointment->fresh()->global_plus_review['reasons'])->toBe(['planned']);
    $this->patch(route('planner.appointment-changes.update', $this->appointment), ['version' => 1, 'state' => ($this->state)(), 'confirmed' => 1])->assertSessionHasNoErrors();
    $this->operation->forceFill(['legacy_status' => 'PROBLÈME RENDEZ-VOUS'])->save();
    ($this->change)();
    $record('PROBLÈME RENDEZ-VOUS');
    expect($this->appointment->fresh()->global_plus_review['before']['operation_status'])->toBe('PROBLÈME RENDEZ-VOUS')
        ->and($this->appointment->fresh()->global_plus_review['after']['operation_status'])->toBe('RDV ATTENTE VISITE')
        ->and($this->appointment->fresh()->global_plus_review['reasons'])->toBe(['schedule']);
});

it('captures post visit status transitions without exposing proof data in the review', function () {
    $this->operation->forceFill(['legacy_status' => 'RDV VISITE'])->save();
    $this->dossier->activities()->create(['author_id' => $this->planner->id, 'kind' => 'post_visit', 'body' => 'Visite de test',
        'changed_fields' => ['operation_id' => $this->operation->id,
            'before' => ['legacy_status' => 'RDV ATTENTE VISITE'], 'after' => ['legacy_status' => 'RDV VISITE'],
            'visit_document_id' => 123, 'control_comment' => 'Private proof not for Global+']]);
    expect($this->appointment->fresh()->global_plus_review_version)->toBe(0);
    $this->get(route('planner.appointment-changes'))->assertOk()->assertSee('Aucun changement')->assertDontSee('Private proof not for Global+');

});

it('refreshes an existing alert after a non-notifiable status without changing its original reasons', function () {
    $this->operation->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
    ($this->change)();
    $before = $this->appointment->fresh()->global_plus_review['before'];
    $counts = app(AppointmentChangeReviews::class)->counts($this->planner);
    app(DossierWorkflow::class)->changeStatus($this->planner, $this->dossier, $this->operation, ['version' => 1, 'status' => 'visited']);
    $appointment = $this->appointment->fresh();
    expect($appointment->global_plus_review['before'])->toBe($before)
        ->and($appointment->global_plus_review['after']['operation_status'])->toBe('RDV VISITE')
        ->and($appointment->global_plus_review['reasons'])->toBe(['schedule'])
        ->and($appointment->global_plus_review_version)->toBe(1)
        ->and(app(AppointmentChangeReviews::class)->counts($this->planner))->toBe($counts);
});

it('renders the authoritative current state of an old stale alert without writing history', function () {
    $this->operation->forceFill(['legacy_status' => 'PROBLÈME RENDEZ-VOUS'])->save();
    ($this->change)();
    $stored = $this->appointment->fresh()->getAttributes();
    DB::table('dossier_operations')->where('id', $this->operation->id)->update(['legacy_status' => 'RDV ATTENTE VISITE']);
    $response = $this->get(route('planner.appointment-changes'))->assertOk()->assertSee('État actuel à reporter');
    $presentation = $response->viewData('presentations')[$this->appointment->id];
    expect($presentation['review']['before']['operation_status'])->toBe('PROBLÈME RENDEZ-VOUS')
        ->and($presentation['review']['after']['operation_status'])->toBe('RDV ATTENTE VISITE')
        ->and($presentation['review']['recorded_after']['operation_status'])->toBe('PROBLÈME RENDEZ-VOUS')
        ->and($this->appointment->fresh()->getAttributes())->toBe($stored);
    $this->patch(route('planner.appointment-changes.update', $this->appointment), ['version' => 1,
        'state' => $presentation['state'], 'confirmed' => 1])->assertSessionHasNoErrors();
    $review = $this->appointment->fresh()->global_plus_review;
    expect($review['after']['operation_status'])->toBe('RDV ATTENTE VISITE')
        ->and($review['recorded_after']['operation_status'])->toBe('PROBLÈME RENDEZ-VOUS')
        ->and($this->dossier->activities()->where('kind', 'global_plus_change_acknowledged')->sole()->changed_fields['review'])->toBe($review);
    $this->operation->update(['legacy_status' => 'RDV VISITE']);
    $response = $this->get(route('planner.appointment-changes', ['status' => 'done']))->assertOk();
    expect($response->viewData('presentations')[$this->appointment->id]['review']['after']['operation_status'])->toBe('RDV ATTENTE VISITE');
});

it('refuses both acknowledgements after a silent source change even if the review version did not change', function (string $field) {
    ($this->change)();
    $state = ($this->state)();
    $bulk = app(AppointmentChangeReviews::class)->bulkPreview($this->planner, []);
    if ($field === 'operation') {
        DB::table('dossier_operations')->where('id', $this->operation->id)->update(['legacy_status' => 'RDV ATTENTE VISITE']);
    } else {
        DB::table('appointments')->where('id', $this->appointment->id)->update(match ($field) {
            'duration' => ['duration_minutes' => 90], 'status' => ['status' => 'cancelled'], 'deleted' => ['deleted_at' => now()],
            'technician' => ['technician_id' => $this->planner->id],
        });
    }
    $this->patch(route('planner.appointment-changes.update', $this->appointment), ['version' => 1, 'state' => $state, 'confirmed' => 1])
        ->assertSessionHasErrors('version');
    $this->patch(route('planner.appointment-changes.bulk'), ['snapshot' => $bulk['snapshot'], 'confirmed' => 1])->assertSessionHasErrors('version');
    expect(Appointment::withTrashed()->find($this->appointment->id)->global_plus_review_pending)->toBeTrue()
        ->and($this->dossier->activities()->where('kind', 'global_plus_change_acknowledged')->count())->toBe(0);
})->with(['operation', 'duration', 'status', 'technician', 'deleted']);

it('requires a displayed current state before an individual acknowledgement', function () {
    ($this->change)();
    $this->patch(route('planner.appointment-changes.update', $this->appointment), ['version' => 1, 'confirmed' => 1])->assertSessionHasErrors('state');
    expect($this->appointment->fresh()->global_plus_review_pending)->toBeTrue();
});

it('ignores status imports MAR observations stale activities and actors without planning or assigned report rights', function (string $case) {
    $actor = $this->planner;
    if ($case === 'mar') {
        $this->appointment->update(['external_source' => 'mymar']);
    } elseif ($case === 'no-author') {
        $actor = null;
    } elseif ($case === 'unassigned-tech' || $case === 'external') {
        $actor = User::factory()->create(['role' => $case === 'external' ? 3 : 2, 'admin' => false]);
    } elseif ($case === 'disabled') {
        config(['crm.v2_enabled' => false]);
    }
    $this->operation->forceFill(['legacy_status' => $case === 'stale' ? 'RAPPORT GENIUS' : 'DOSSIER ANNULE'])->save();
    $this->dossier->activities()->create(['author_id' => $actor?->id, 'kind' => 'status_changed', 'body' => 'Statut de test',
        'changed_fields' => ['operation_id' => $this->operation->id, 'appointment_id' => $this->appointment->id,
            'previous_status' => 'RDV ATTENTE VISITE', 'status' => 'DOSSIER ANNULE']]);
    expect($this->appointment->fresh()->global_plus_review_version)->toBe(0);
})->with(['mar', 'no-author', 'unassigned-tech', 'external', 'disabled', 'stale']);

it('renders legacy reviews without inventing historical status values and escapes unknown labels', function () {
    ($this->change)();
    $review = $this->appointment->fresh()->global_plus_review;
    foreach (['before', 'after'] as $side) {
        unset($review[$side]['operation_status'], $review[$side]['appointment_status']);
    }
    $this->appointment->forceFill(['global_plus_review' => $review])->saveQuietly();
    $response = $this->get(route('planner.appointment-changes'))->assertOk()->assertSee('État actuel à reporter');
    expect($response->viewData('presentations')[$this->appointment->id]['review']['before'])->not->toHaveKeys(['operation_status', 'appointment_status']);
    $review['before']['operation_status'] = '<script>unsafe</script>';
    $this->appointment->forceFill(['global_plus_review' => $review])->saveQuietly();
    $this->get(route('planner.appointment-changes'))->assertOk()->assertSee('&lt;script&gt;unsafe&lt;/script&gt;', false)
        ->assertDontSee('<script>unsafe</script>', false);
});

it('orders status only reviews by the time of the change not by the unchanged appointment timestamp', function () {
    $other = $this->appointment->replicate();
    $other->forceFill(['updated_at' => now()->addDay()])->save();
    $other->update(['starts_at' => '2026-11-24 15:00']);
    $other->update(['status' => 'cancelled']);
    $this->travel(2)->minutes();
    $this->operation->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
    app(DossierWorkflow::class)->changeStatus($this->planner, $this->dossier, $this->operation, ['version' => 1, 'status' => 'cancelled']);
    $this->get(route('planner.appointment-changes'))->assertOk()
        ->assertSeeInOrder(['id="rdv-'.$this->appointment->id.'"', 'id="rdv-'.$other->id.'"'], false);
});

it('does not alert on duration or other business status changes', function (string $status) {
    $this->operation->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
    $this->appointment->update(['ends_at' => '2026-11-24 11:30', 'duration_minutes' => 90]);
    app(DossierWorkflow::class)->changeStatus($this->planner, $this->dossier, $this->operation, ['version' => 1, 'status' => $status]);
    expect($this->appointment->fresh()->global_plus_review_version)->toBe(0);
})->with(['pending', 'awaiting_visit', 'visited', 'rt_control', 'non_compliant', 'recontrol', 'report']);

it('confirms all filtered pages atomically and keeps individual confirmation available', function () {
    ($this->change)();
    for ($i = 0; $i < 24; $i++) {
        $a = $this->appointment->replicate();
        $a->save();
    }
    $this->get(route('planner.appointment-changes'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertViewHas('appointments', fn ($p) => $p->count() === 20 && $p->total() === 25)->assertSee('Marquer comme reporté');
    $bulk = app(AppointmentChangeReviews::class)->bulkPreview($this->planner, ['q' => 'LOT DEMO']);
    expect($bulk['count'])->toBe(25);
    $this->patch(route('planner.appointment-changes.bulk'), ['snapshot' => $bulk['snapshot']])->assertSessionHasErrors('confirmed');
    $this->patch(route('planner.appointment-changes.bulk'), ['snapshot' => $bulk['snapshot'], 'confirmed' => 1])->assertSessionHasNoErrors();
    expect(Appointment::where('global_plus_review_pending', true)->count())->toBe(0)
        ->and($this->dossier->activities()->where('kind', 'global_plus_change_acknowledged')->count())->toBe(25);
    $this->patch(route('planner.appointment-changes.bulk'), ['snapshot' => $bulk['snapshot'], 'confirmed' => 1])->assertSessionHasNoErrors();
    expect($this->dossier->activities()->where('kind', 'global_plus_change_acknowledged')->count())->toBe(25);
});

it('rejects an entire bulk when one visit changed and never includes later arrivals', function () {
    ($this->change)();
    $other = $this->appointment->replicate();
    $other->save();
    $bulk = app(AppointmentChangeReviews::class)->bulkPreview($this->planner, []);
    $new = $this->appointment->replicate();
    $new->save();
    $other->update(['starts_at' => '2026-11-24 16:00']);
    $this->patch(route('planner.appointment-changes.bulk'), ['snapshot' => $bulk['snapshot'], 'confirmed' => 1])->assertSessionHasErrors('version');
    expect(Appointment::where('global_plus_review_pending', true)->count())->toBe(3)
        ->and($this->dossier->activities()->where('kind', 'global_plus_change_acknowledged')->count())->toBe(0);
    $bulk = app(AppointmentChangeReviews::class)->bulkPreview($this->planner, []);
    $later = $this->appointment->replicate();
    $later->save();
    $this->patch(route('planner.appointment-changes.bulk'), ['snapshot' => $bulk['snapshot'], 'confirmed' => 1])->assertSessionHasNoErrors();
    expect($later->fresh()->global_plus_review_pending)->toBeTrue();
});

it('binds bulk confirmation to the actor expiry and authenticated selection', function (string $case) {
    ($this->change)();
    $bulk = app(AppointmentChangeReviews::class)->bulkPreview($this->planner, []);
    if ($case === 'actor') {
        $this->actingAs(User::factory()->create(['role' => 1, 'admin' => false]));
    }
    if ($case === 'expired') {
        $this->travel(16)->minutes();
    }
    if ($case === 'tampered') {
        $bulk['snapshot'] .= 'x';
    }
    $this->patch(route('planner.appointment-changes.bulk'), ['snapshot' => $bulk['snapshot'], 'confirmed' => 1])->assertSessionHasErrors('snapshot');
    expect($this->appointment->fresh()->global_plus_review_pending)->toBeTrue();
})->with(['actor', 'expired', 'tampered']);

it('excludes old out of scope histories without clearing them or acknowledging them', function () {
    ($this->change)();
    $review = $this->appointment->fresh()->global_plus_review;
    unset($review['reasons']);
    $review['before']['starts_at'] = $review['after']['starts_at'];
    $review['before']['operation_status'] = 'RDV ATTENTE VISITE';
    $review['after']['operation_status'] = 'RDV VISITE';
    $this->appointment->forceFill(['global_plus_review' => $review])->saveQuietly();
    expect(app(AppointmentChangeReviews::class)->counts($this->planner)['pending'])->toBe(0);
    $this->get(route('planner.appointment-changes'))->assertSee('Aucun changement');
    $this->get(route('v2.dossiers.show', $this->dossier))->assertOk()->assertDontSee('À reporter sur Global+');
    $this->get(route('planner.appointment-changes', ['status' => 'excluded']))->assertSee('historique conservé')->assertDontSee('Marquer comme reporté');
    expect($this->appointment->fresh()->global_plus_review_pending)->toBeTrue()->and($this->appointment->fresh()->global_plus_review)->toBe($review);
    $this->patch(route('planner.appointment-changes.update', $this->appointment), ['state' => ($this->state)(), 'version' => 1, 'confirmed' => 1])->assertUnprocessable();
});

it('keeps every unrelated legacy status out of both the page and its counter', function (string $before, string $after) {
    ($this->change)();
    $review = $this->appointment->fresh()->global_plus_review;
    unset($review['reasons']);
    $review['before']['starts_at'] = $review['after']['starts_at'];
    $review['before']['operation_status'] = $before;
    $review['after']['operation_status'] = $after;
    $review['after']['appointment_status'] = 'cancelled';
    $review['after']['duration_minutes'] = 90;
    $this->appointment->forceFill(['global_plus_review' => $review])->saveQuietly();
    $this->get(route('planner.appointment-changes'))->assertOk()->assertViewHas('appointments', fn ($rows) => $rows->total() === 0);
    expect(app(AppointmentChangeReviews::class)->counts($this->planner)['pending'])->toBe(0)
        ->and(app(AppointmentChangeReviews::class)->bulkPreview($this->planner, []))->toBeNull()
        ->and($this->appointment->fresh()->global_plus_review)->toBe($review);
})->with([
    ['RDV ATTENTE VISITE', 'RDV VISITE'], ['RDV ATTENTE VISITE', 'CONTROLE RT'], ['RDV ATTENTE VISITE', 'NON CONFORMITES'],
    ['RDV ATTENTE VISITE', 'RECONTROLE'], ['RDV ATTENTE VISITE', 'RAPPORT GENIUS'], ['RDV ATTENTE VISITE', 'PRISE DE RDV'],
    ['PRISE DE RDV', 'DOSSIER ANNULE'], ['PROBLÈME RENDEZ-VOUS', 'DOSSIER ANNULE'], ['PRISE DE RDV', 'RDV ATTENTE VISITE'],
]);

it('loads current presentations in a bounded number of queries for a whole page', function () {
    ($this->change)();
    for ($i = 0; $i < 19; $i++) {
        $this->appointment->replicate()->save();
    }
    DB::enableQueryLog();
    try {
        DB::flushQueryLog();
        $service = app(AppointmentChangeReviews::class);
        $appointments = $service->search($this->planner, []);
        foreach ($appointments as $appointment) {
            $service->presentation($appointment);
        }
        expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(9);
    } finally {
        DB::disableQueryLog();
    }
});

it('keeps the maximum bulk selection within the accepted encrypted form size', function () {
    ($this->change)();
    $attributes = Arr::except($this->appointment->fresh()->getAttributes(), ['id']);
    Appointment::insert(array_fill(0, AppointmentChangeReviews::MAX_BULK - 1, $attributes));
    $bulk = app(AppointmentChangeReviews::class)->bulkPreview($this->planner, []);
    expect($bulk['count'])->toBe(AppointmentChangeReviews::MAX_BULK)
        ->and(strlen($bulk['snapshot']))->toBeLessThanOrEqual(262144);
});

it('filters reviews and bulk confirmation by sheet while keeping the shared counter unchanged', function () {
    ($this->change)();
    $secondService = Service::create(['type' => 'VOLONTAIRE', 'name' => 'Fiche volontaire', 'average_duration_minutes' => 60]);
    $other = $this->appointment->replicate();
    $other->forceFill(['service_id' => $secondService->id])->save();
    $filters = ['service_id' => $this->appointment->service_id];
    $response = $this->get(route('planner.appointment-changes', $filters))->assertOk()
        ->assertViewHas('appointments', fn ($rows) => $rows->total() === 1)->assertSee('Fiche technique');
    expect($response->viewData('serviceOptions'))->toHaveCount(2);
    $bulk = app(AppointmentChangeReviews::class)->bulkPreview($this->planner, $filters);
    expect($bulk['count'])->toBe(1)->and(app(AppointmentChangeReviews::class)->counts($this->planner)['pending'])->toBe(2);
    $this->patch(route('planner.appointment-changes.bulk'), ['snapshot' => $bulk['snapshot'], 'confirmed' => 1])->assertSessionHasNoErrors();
    expect($other->fresh()->global_plus_review_pending)->toBeTrue()->and(app(AppointmentChangeReviews::class)->counts($this->planner)['pending'])->toBe(1);
});

it('exposes read only refresh fragments and accurate planned versus modified sheet counts', function () {
    $this->operation->forceFill(['legacy_status' => 'PRISE DE RDV'])->save();
    app(DossierWorkflow::class)->changeStatus($this->planner, $this->dossier, $this->operation, ['version' => 1, 'status' => 'awaiting_visit']);
    $before = $this->appointment->fresh()->getAttributes();
    $response = $this->getJson(route('planner.appointment-changes'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('services.0.planned', 1)->assertJsonPath('services.0.modified', 0);
    expect($response->json('results'))->toContain('RDV planifié')->and($this->appointment->fresh()->getAttributes())->toBe($before);
    ($this->change)();
    $this->getJson(route('planner.appointment-changes'))->assertOk()->assertJsonPath('services.0.planned', 0)->assertJsonPath('services.0.modified', 1);
    $this->getJson(route('planner.appointment-changes', ['service_id' => 'bad']))->assertUnprocessable();
    $this->getJson(route('planner.appointment-changes', ['status' => 'excluded']))->assertOk();
});

it('does not claim a planification for a withdrawn or missing appointment', function () {
    $this->appointment->update(['status' => 'cancelled']);
    $this->operation->forceFill(['legacy_status' => 'PRISE DE RDV'])->save();
    app(DossierWorkflow::class)->changeStatus($this->planner, $this->dossier, $this->operation, ['version' => 1, 'status' => 'awaiting_visit']);
    expect($this->appointment->fresh()->global_plus_review_pending)->toBeFalse();
});
