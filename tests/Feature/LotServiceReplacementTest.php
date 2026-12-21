<?php

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    Http::preventStrayRequests();
    $this->actor = User::factory()->create(['role' => 0, 'admin' => false]);
    $this->actingAs($this->actor);
    $make = fn ($name, $minutes = 30, $period = []) => Service::create([
        'type' => Service::TYPE_COFFRAC, 'name' => $name, 'average_duration_minutes' => $minutes, ...$period,
    ]);
    $this->source = $make('BAR-TH-174');
    $this->other = $make('BAT-TH-125');
    $this->old = $make('BAR-TH-171 (2025)', 45, ['valid_until' => '2025-12-31']);
    $this->new = $make('BAR TH 171 (2026)', 65, ['valid_from' => '2026-01-01']);
    $this->lot = Lot::create(['name' => 'Lot mixte', 'type' => Lot::TYPE_FULL_CONTROL,
        'status' => Lot::STATUS_IN_PROGRESS, 'service_id' => $this->source->id, 'created_by' => $this->actor->id]);
    $this->addRow = function (?string $date = null, ?Service $sheet = null) {
        $sheet ??= $this->source;
        $reference = 'DOS-'.(Dossier::count() + 1);
        $dossier = Dossier::create(['reference' => $reference, 'address' => 'Paris', 'city' => 'Paris']);
        $op = $dossier->operations()->forceCreate(['service_id' => $sheet->id, 'legacy_status' => 'PRISE DE RDV']);
        return $this->lot->appointments()->forceCreate(['source' => LotAppointment::SOURCE_CRM_LINK,
            'customer_name' => $reference, 'service_id' => $sheet->id, 'dossier_operation_id' => $op->id,
            'status' => LotAppointment::STATUS_PENDING, 'engagement_date' => $date, 'duration_minutes' => 30]);
    };
    $this->preview = route('manager.lots.service-preview', $this->lot);
    $this->save = route('manager.lots.update', $this->lot);
    $this->data = ['name' => $this->lot->name, 'type' => $this->lot->type,
        'source_service_id' => $this->source->id, 'service_id' => $this->new->id];
    $this->confirm = fn ($token) => $this->patchJson($this->save, $this->data + ['service_confirmation' => $token]);
});

it('offers all original sheets from either editor even when rows are filtered out', function () {
    ($this->addRow)();
    ($this->addRow)('2025-12-31');
    ($this->addRow)(null, $this->other);
    $sources = [['id' => $this->source->id, 'count' => 2], ['id' => $this->other->id, 'count' => 1]];
    $this->get(route('manager.lots'))->assertOk()->assertSee('data-lot-service', false)
        ->assertSee('"service_sources":'.json_encode($sources), false);
    $this->get(route('manager.lots.show', [$this->lot, 'appointment_q' => 'no-matches']))
        ->assertOk()->assertSee('name="service_confirmation"', false)
        ->assertSee(json_encode($sources), false);
});

it('previews and updates only the selected sheet with the inclusive variant of each quote', function () {
    $old = ($this->addRow)('2025-12-31');
    $new = ($this->addRow)('2026-01-01');
    $undated = ($this->addRow)();
    $unrelated = ($this->addRow)('2025-12-31', $this->other)->refresh();
    $before = $old->crmOperation->dossier->version;
    $token = $this->postJson($this->preview, $this->data)->assertOk()
        ->assertJsonPath('changed', 3)->assertJsonPath('unchanged', 1)->assertJsonPath('other', 1)
        ->assertJsonPath('without_date', 1)->assertJsonCount(2, 'variants')->json('confirmation');
    expect($old->fresh()->crmOperation->service_id)->toBe($this->source->id);
    ($this->confirm)($token)->assertRedirect()->assertSessionHasNoErrors();
    foreach ([[$old, $this->old], [$new, $this->new], [$undated, $this->new]] as [$row, $sheet]) {
        $row->refresh();
        expect($row->service_id)->toBe($sheet->id)->and($row->service_name)->toBe($sheet->name)
            ->and($row->duration_minutes)->toBe($sheet->average_duration_minutes)
            ->and($row->crmOperation->service_id)->toBe($sheet->id)
            ->and($row->crmOperation->dossier->version)->toBe($before + 1)
            ->and($row->crmOperation->dossier->activities()->sole()->changed_fields['engagement_date'])->toBe($row->engagement_date);
    }
    expect($this->lot->fresh()->service_id)->toBe($this->new->id)
        ->and($unrelated->fresh()->getAttributes())->toEqual($unrelated->getAttributes())
        ->and($unrelated->crmOperation->service_id)->toBe($this->other->id)
        ->and(Dossier::count())->toBe(4);
});

it('replaces a secondary sheet without altering the default or overwriting other rows on rename', function () {
    $first = ($this->addRow)();
    $secondary = ($this->addRow)(null, $this->other);
    $secondary->update(['source' => 'import']);
    $this->patchJson($this->save, ['name' => 'Renommé', 'type' => $this->lot->type, 'service_id' => $this->source->id])->assertRedirect();
    expect($secondary->fresh()->service_id)->toBe($this->other->id);
    $this->data['source_service_id'] = $this->other->id;
    $token = $this->postJson($this->preview, $this->data)->assertOk()->assertJsonPath('changed', 1)->json('confirmation');
    ($this->confirm)($token)->assertRedirect();
    expect($this->lot->fresh()->service_id)->toBe($this->source->id)
        ->and($secondary->fresh()->crmOperation->service_id)->toBe($this->new->id)
        ->and($first->fresh()->crmOperation->service_id)->toBe($this->source->id);
});

it('keeps scheduled times and checks technician permissions against the resolved variant even on legacy links', function () {
    $tech = User::factory()->create(['role' => 2, 'admin' => false]);
    $tech->services()->attach([$this->source->id, $this->old->id]);
    $visits = [];
    foreach (['2025-12-31', '2026-01-01'] as $date) {
        $row = ($this->addRow)($date);
        $op = $row->crmOperation;
        $op->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
        $visit = $op->appointments()->forceCreate([
            'technician_id' => $tech->id, 'service_id' => $this->source->id, 'created_by' => $this->actor->id,
            'status' => Appointment::STATUS_SCHEDULED, 'customer_first_name' => 'Test', 'customer_last_name' => 'Test',
            'customer_phone' => '', 'address' => 'Paris', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
            'duration_minutes' => 60,
        ]);
        $row->forceFill(['source' => 'import', 'appointment_id' => $visit->id, 'dossier_operation_id' => null,
            'status' => LotAppointment::STATUS_PLACED])->save();
        $visits[] = $visit;
    }
    $token = $this->postJson($this->preview, $this->data)->assertOk()->assertJsonPath('scheduled', 1)
        ->assertJsonPath('changed', 1)->assertJsonPath('unchanged', 1)->json('confirmation');
    ($this->confirm)($token)->assertRedirect();
    $slot = ['starts_at', 'ends_at', 'duration_minutes', 'technician_id'];
    expect($visits[0]->fresh()->service_id)->toBe($this->old->id)
        ->and($visits[0]->fresh()->only($slot))->toEqual($visits[0]->only($slot))
        ->and($visits[0]->fresh()->dossierOperation->service_id)->toBe($this->old->id)
        ->and($visits[1]->fresh()->service_id)->toBe($this->source->id)
        ->and($visits[1]->fresh()->dossierOperation->service_id)->toBe($this->source->id);
});

it('leaves billed, reported, exported and ambiguous or uncovered rows intact', function () {
    $eligible = ($this->addRow)();
    $billed = ($this->addRow)();
    $billed->crmOperation->dossier->billings()->create(['dossier_operation_id' => $billed->dossier_operation_id,
        'source' => 'native', 'marked_by' => $this->actor->id, 'marked_at' => now()]);
    $reported = ($this->addRow)();
    $reported->crmOperation->forceFill(['legacy_status' => 'RAPPORT GENIUS'])->save();
    $exported = ($this->addRow)();
    $exported->update(['global_plus_demand_id' => '100']);
    $sent = ($this->addRow)();
    $sent->crmOperation->forceFill(['global_plus_export' => ['demand_id' => 101]])->save();
    $gap = ($this->addRow)('2024-01-01');
    $overlap = ($this->addRow)('2026-01-01');
    $this->old->update(['valid_from' => '2025-01-01', 'valid_until' => '2026-01-01']);
    $token = $this->postJson($this->preview, $this->data)->assertOk()->assertJsonPath('changed', 1)
        ->assertJsonPath('unchanged', 6)->assertJsonCount(5, 'excluded')->json('confirmation');
    ($this->confirm)($token)->assertRedirect();
    expect($eligible->fresh()->service_id)->toBe($this->new->id);
    foreach ([$billed, $reported, $exported, $sent, $gap, $overlap] as $protected) {
        expect($protected->fresh()->service_id)->toBe($this->source->id)
            ->and($protected->fresh()->crmOperation->service_id)->toBe($this->source->id);
    }
    Http::assertNothingSent();
});

it('requires a current confirmation and rolls back if the quote date changed', function () {
    $row = ($this->addRow)('2025-12-31');
    $this->patchJson($this->save, $this->data)->assertJsonValidationErrors('service_id');
    $token = $this->postJson($this->preview, $this->data)->assertOk()->json('confirmation');
    $row->update(['engagement_date' => '2026-01-01']);
    ($this->confirm)($token)->assertJsonValidationErrors('service_id');
    expect($this->lot->fresh()->service_id)->toBe($this->source->id)
        ->and($row->fresh()->crmOperation->service_id)->toBe($this->source->id);
    $this->lot->update(['status' => Lot::STATUS_ARCHIVED]);
    $this->postJson($this->preview, $this->data)->assertJsonValidationErrors('service_id');
    $this->actingAs(User::factory()->create(['role' => 1, 'admin' => false]))
        ->postJson($this->preview, $this->data)->assertForbidden();
});

it('preserves inherited protected sheets and creates only matching missing full-control dossiers', function () {
    $pending = $this->lot->appointments()->create(['customer_name' => 'Import', 'address' => 'Paris',
        'status' => LotAppointment::STATUS_PENDING, 'engagement_date' => '2025-03-01']);
    $protected = $this->lot->appointments()->create(['customer_name' => 'Protégé',
        'status' => LotAppointment::STATUS_PENDING, 'added_to_global_plus' => true]);
    $other = $this->lot->appointments()->create(['customer_name' => 'Autre',
        'status' => LotAppointment::STATUS_PENDING, 'service_id' => $this->other->id]);
    $token = $this->postJson($this->preview, $this->data)->assertOk()
        ->assertJsonPath('changed', 1)->assertJsonPath('unchanged', 2)->json('confirmation');
    ($this->confirm)($token)->assertRedirect();
    expect($pending->fresh()->crmOperation->service_id)->toBe($this->old->id)
        ->and($protected->fresh()->service_id)->toBe($this->source->id)
        ->and($protected->fresh()->dossier_operation_id)->toBeNull()
        ->and($other->fresh()->dossier_operation_id)->toBeNull()
        ->and(Dossier::count())->toBe(1);
});

it('binds confirmation to the target, actor and period and rejects stale previews', function () {
    $row = ($this->addRow)();
    $token = $this->postJson($this->preview, $this->data)->assertOk()->json('confirmation');
    $this->patchJson($this->save, ['service_id' => $this->other->id, 'service_confirmation' => $token] + $this->data)
        ->assertJsonValidationErrors('service_id');
    $this->actingAs(User::factory()->create(['role' => 0]));
    ($this->confirm)($token)->assertJsonValidationErrors('service_id');
    $this->actingAs($this->actor);
    $this->travel(11)->minutes();
    ($this->confirm)($token)->assertJsonValidationErrors('service_id');
    expect($row->fresh()->service_id)->toBe($this->source->id);
});

it('reverts the entire change when another part of lot editing fails', function () {
    $row = ($this->addRow)();
    $token = $this->postJson($this->preview, $this->data)->assertOk()->json('confirmation');
    $this->data['tracking'] = ['unknown' => ['enabled' => 1]];
    ($this->confirm)($token)->assertJsonValidationErrors('tracking');
    expect($this->lot->fresh()->service_id)->toBe($this->source->id)
        ->and($row->fresh()->service_id)->toBe($this->source->id)
        ->and($row->fresh()->crmOperation->service_id)->toBe($this->source->id)
        ->and($row->crmOperation->dossier->activities()->count())->toBe(0);
});

it('reads the catalog and linked dossiers in batches instead of per row', function () {
    $measure = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->postJson($this->preview, $this->data)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    ($this->addRow)('2025-03-01');
    $single = $measure();
    for ($i = 0; $i < 25; $i++) {
        ($this->addRow)('2026-03-01');
    }
    expect($measure())->toBeLessThanOrEqual($single + 1);
});
