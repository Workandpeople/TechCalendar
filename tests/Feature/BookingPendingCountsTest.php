<?php

use App\Jobs\RefreshMymarBookingCount;
use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\Service;
use App\Models\User;
use App\Services\BookingPendingCounts;
use App\Services\Mymar\MymarBookingReaderSettings;
use App\Services\Mymar\MymarPendingBookingCount;
use App\Services\Mymar\MymarPendingBookings;
use App\Services\PlanningCounterCache;
use Carbon\Carbon;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true, 'cache.default' => 'array']);
    Cache::flush();
    Http::preventStrayRequests();
    Queue::fake();
    $this->actor = User::factory()->create(['role' => 1, 'admin' => false]);
    $this->service = Service::create(['type' => 'COFFRAC', 'name' => 'Compteur fictif', 'average_duration_minutes' => 60]);
    $this->marConfiguration = null;
    $settings = Mockery::mock(MymarBookingReaderSettings::class);
    $settings->shouldReceive('load')->andReturnUsing(fn () => $this->marConfiguration);
    $settings->shouldReceive('token')->andReturn(str_repeat('0123456789abcdef', 4));
    app()->instance(MymarBookingReaderSettings::class, $settings);
    $this->enableMar = function () {
        $this->marConfiguration = ['read_enabled' => true, 'writes_enabled' => false, 'port' => 19847, 'generation' => (string) Str::uuid()];
    };
    $this->operation = function (?Dossier $dossier = null, array $attributes = []) {
        $dossier ??= Dossier::create(['reference' => (string) Str::uuid(), 'first_name' => 'Test', 'last_name' => 'COMPTEUR', 'address' => 'Adresse fictive', 'city' => 'Paris']);
        $operation = $dossier->operations()->create(['service_id' => $this->service->id]);
        $operation->forceFill(['legacy_status' => 'PRISE DE RDV', ...$attributes])->save();

        return $operation;
    };
    $this->lot = fn (array $attributes = []) => Lot::create(['name' => 'Lot compteur', 'type' => Lot::TYPE_FULL_CONTROL,
        'status' => Lot::STATUS_IN_PROGRESS, 'created_by' => $this->actor->id, ...$attributes]);
    $this->row = fn (Lot $lot, array $attributes = []) => $lot->appointments()->create([
        'customer_name' => 'Bénéficiaire fictif', 'status' => LotAppointment::STATUS_PENDING, ...$attributes,
    ]);
});

afterEach(fn () => Carbon::setTestNow());

it('counts operations rather than distinct dossiers and excludes deleted or nonpending records', function () {
    $first = ($this->operation)();
    ($this->operation)($first->dossier);
    ($this->operation)(attributes: ['legacy_status' => 'RDV ATTENTE VISITE']);
    ($this->operation)()->dossier->delete();
    ($this->operation)(attributes: ['source' => 'lot']);
    $counts = app(BookingPendingCounts::class)->snapshot();
    expect($counts)->toBe(['sources' => ['cofrac' => 2, 'lots' => 0, 'mar' => 0], 'total' => 2, 'complete' => true]);
    Http::assertNothingSent();
});

it('counts only remaining physical lot targets including sampling and explicit targets', function () {
    $full = ($this->lot)();
    ($this->row)($full);
    ($this->row)($full, ['status' => LotAppointment::STATUS_NEEDS_REVIEW]);
    ($this->row)($full, ['status' => LotAppointment::STATUS_NOT_PLACED]);
    ($this->row)($full, ['excluded_from_lot_stats' => true]);
    ($this->row)($full, ['processing_mode' => LotAppointment::PROCESSING_MODE_CONTACT]);
    $sample = ($this->lot)(['type' => Lot::TYPE_SAMPLE_CONTROL, 'sampling_percentage' => 30]);
    foreach (range(1, 10) as $i) {
        ($this->row)($sample, $i === 1 ? ['status' => LotAppointment::STATUS_PLACED] : []);
    }
    $manual = ($this->lot)(['physical_appointment_target_count' => 1]);
    ($this->row)($manual);
    ($this->row)($manual);
    ($this->row)(($this->lot)(['type' => Lot::TYPE_FULL_CONTACT_CONTROL]));
    ($this->row)(($this->lot)(['status' => Lot::STATUS_ARCHIVED]));
    $finished = ($this->lot)(['physical_appointment_target_count' => 1]);
    ($this->row)($finished, ['status' => LotAppointment::STATUS_PLACED]);
    ($this->row)($finished);
    expect(app(BookingPendingCounts::class)->snapshot()['sources']['lots'])->toBe(5);
});

it('does not count a lot row twice when its linked operation is already in the native booking queue', function () {
    $operation = ($this->operation)(attributes: ['source' => 'lot']);
    $lot = ($this->lot)();
    ($this->row)($lot)->forceFill(['dossier_operation_id' => $operation->id])->save();
    expect(app(BookingPendingCounts::class)->snapshot()['sources'])->toBe(['cofrac' => 0, 'lots' => 1, 'mar' => 0]);
    Appointment::forceCreate(['service_id' => $this->service->id, 'dossier_operation_id' => $operation->id, 'technician_id' => $this->actor->id, 'created_by' => $this->actor->id,
        'customer_first_name' => 'Test', 'customer_last_name' => 'Compteur', 'customer_phone' => '', 'address' => 'Adresse fictive',
        'duration_minutes' => 60, 'status' => Appointment::STATUS_PROBLEM, 'starts_at' => now(), 'ends_at' => now()->addHour()]);
    expect(app(BookingPendingCounts::class)->snapshot()['sources'])->toBe(['cofrac' => 1, 'lots' => 0, 'mar' => 0]);
});

it('counts only the physical objective of hybrid lots and respects a zero manual target', function () {
    $hybrid = ($this->lot)(['type' => Lot::TYPE_HYBRID_LOCATION_CONTACT, 'physical_sampling_percentage' => 30, 'contact_sampling_percentage' => 70]);
    foreach (range(1, 10) as $i) {
        ($this->row)($hybrid, match ($i) {
            1 => ['status' => LotAppointment::STATUS_PLACED],
            2, 3 => ['processing_mode' => LotAppointment::PROCESSING_MODE_CONTACT, 'contact_satisfaction' => true],
            default => [],
        });
    }
    ($this->row)(($this->lot)(['physical_appointment_target_count' => 0]));
    expect(app(BookingPendingCounts::class)->snapshot()['sources']['lots'])->toBe(2);
});

it('deducts native queued rows from sampling objectives without deducting already processed rows twice', function (bool $processed) {
    $operation = ($this->operation)(attributes: ['source' => 'lot']);
    Appointment::forceCreate(['service_id' => $this->service->id, 'dossier_operation_id' => $operation->id, 'technician_id' => $this->actor->id, 'created_by' => $this->actor->id,
        'customer_first_name' => 'Test', 'customer_last_name' => 'Compteur', 'customer_phone' => '', 'address' => 'Adresse fictive',
        'duration_minutes' => 60, 'status' => Appointment::STATUS_PROBLEM, 'starts_at' => now(), 'ends_at' => now()->addHour()]);
    $sample = ($this->lot)(['type' => Lot::TYPE_SAMPLE_CONTROL, 'sampling_percentage' => 30]);
    ($this->row)($sample, ['processing_mode' => $processed ? LotAppointment::PROCESSING_MODE_PHYSICAL : null])
        ->forceFill(['dossier_operation_id' => $operation->id])->save();
    foreach (range(1, 9) as $i) {
        ($this->row)($sample);
    }
    expect(app(BookingPendingCounts::class)->snapshot()['sources'])->toBe(['cofrac' => 1, 'lots' => 2, 'mar' => 0]);
})->with([false, true]);

it('uses aggregate queries without the booking page lot limit or loading individual rows', function () {
    foreach (range(1, 65) as $i) {
        ($this->row)(($this->lot)());
    }
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(app(BookingPendingCounts::class)->snapshot()['total'])->toBe(65);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($queries)->toHaveCount(2);
});

it('reuses the local counts for polling and refreshes the snapshot after a planning action', function () {
    $operation = ($this->operation)();
    $this->actingAs($this->actor);
    $url = route('planner.book.counts');
    $poll = ['X-Planning-Count-Mode' => 'poll'];
    $this->getJson($url, $poll)->assertOk()->assertJsonPath('total', 1);
    DB::table('dossier_operations')->where('id', $operation->id)->update(['legacy_status' => 'RDV ATTENTE VISITE']);
    $this->getJson($url, $poll)->assertOk()->assertJsonPath('total', 1);
    $this->getJson($url)->assertOk()->assertJsonPath('total', 0);
    $this->getJson($url, $poll)->assertOk()->assertJsonPath('total', 0);

    ($this->operation)();
    $this->travel(16)->seconds();
    $this->getJson($url, $poll)->assertOk()->assertJsonPath('total', 1);
    Http::assertNothingSent();
});

it('refreshes polling and page counts on committed changes, not on rollback', function () {
    $operation = ($this->operation)();
    $lot = ($this->lot)();
    $row = ($this->row)($lot);
    $snapshot = fn () => app(BookingPendingCounts::class)->snapshot(refreshIndicators: false)['total'];
    expect($snapshot())->toBe(2);
    DB::beginTransaction();
    $operation->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save();
    expect($snapshot())->toBe(2);
    DB::rollBack();
    expect($snapshot())->toBe(2);
    DB::transaction(fn () => $operation->refresh()->forceFill(['legacy_status' => 'RDV ATTENTE VISITE'])->save());
    $this->actingAs($this->actor)->getJson(route('planner.book.counts'), ['X-Planning-Count-Mode' => 'poll'])
        ->assertOk()->assertJsonPath('total', 1);
    $row->update(['status' => LotAppointment::STATUS_PLACED]);
    expect($snapshot())->toBe(0);
    $row->update(['status' => LotAppointment::STATUS_PENDING]);
    expect($snapshot())->toBe(1);
    $lot->update(['status' => Lot::STATUS_COMPLETED]);
    expect($snapshot())->toBe(0);
    $operation->forceFill(['legacy_status' => 'PRISE DE RDV'])->save();
    expect($snapshot())->toBe(1);
    $operation->dossier->delete();
    expect($snapshot())->toBe(0);
    $operation->dossier->restore();
    expect($snapshot())->toBe(1);
    Http::assertNothingSent();
});

it('does not republish a stale computation that overlapped a booking', function () {
    $scope = PlanningCounterCache::bookingScope();
    PlanningCounterCache::snapshot($scope, function () use ($scope) {
        app(PlanningCounterCache::class)->invalidate($scope);
        PlanningCounterCache::snapshot($scope, fn () => ['total' => 0], true);

        return ['total' => 1];
    }, false);
    expect(PlanningCounterCache::snapshot($scope, fn () => ['total' => 2], false))->toBe(['total' => 0]);
});

it('keeps both count limits separate from each other and other CRM actions', function () {
    $this->actingAs($this->actor);
    $signature = sha1((string) $this->actor->getAuthIdentifier());
    RateLimiter::increment($signature, 60, 60);
    $this->getJson(route('planner.incidents.counts'))->assertOk();
    $this->getJson(route('planner.book.counts'))->assertOk();
    RateLimiter::increment('planning-incidents-count'.$signature, 60, 20);
    $this->getJson(route('planner.incidents.counts'))->assertTooManyRequests();
    $this->getJson(route('planner.book.counts'))->assertOk();
    Http::assertNothingSent();
});

it('reads only the MAR after works aggregate asynchronously and reuses it on every page', function () {
    ($this->enableMar)();
    ($this->operation)();
    ($this->operation)();
    ($this->row)(($this->lot)());
    Http::fake(['http://127.0.0.1:19847/v1/pending-bookings/count' => Http::response([
        'format' => 'cofrac.mymar-pending-booking-count', 'version' => 1, 'count' => 427,
    ])]);
    $this->actingAs($this->actor)->get(route('v2.dossiers.index'))->assertOk()->assertSee('MAR : indisponible');
    Http::assertNothingSent();
    $this->getJson(route('planner.book.counts'))->assertOk()->assertExactJson([
        'sources' => ['cofrac' => 2, 'lots' => 1, 'mar' => 427], 'total' => 430, 'complete' => true,
    ])->assertHeader('Cache-Control', 'no-store, private');
    foreach (['v2.dossiers.index', 'planner.book', 'planner.appointments.modify', 'profile'] as $route) {
        $response = $this->get(route($route))->assertOk()->assertSee('data-booking-counts-url=', false);
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());
        $badges = (new DOMXPath($document))->query('//span[@data-booking-pending-count]');
        expect($badges->length)->toBe(2);
        foreach ($badges as $badge) {
            expect(trim($badge->textContent))->toBe('430')->and($badge->getAttribute('title'))->toContain('Cofrac : 2', 'Lots : 1', 'MAR : 427');
        }
    }
    $this->getJson(route('planner.book.counts'))->assertOk();
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'GET' && $request->url() === 'http://127.0.0.1:19847/v1/pending-bookings/count');
    Queue::assertNothingPushed();
});

it('refreshes the shared MAR counter off the HTTP path and respects invalidation and outages', function () {
    config(['queue.default' => 'database']);
    ($this->enableMar)();
    Http::fakeSequence()
        ->push(['format' => 'cofrac.mymar-pending-booking-count', 'version' => 1, 'count' => 8])
        ->push(['format' => 'cofrac.mymar-pending-booking-count', 'version' => 1, 'count' => 0])
        ->pushStatus(503);
    $this->actingAs($this->actor);
    $url = route('planner.book.counts');
    $this->getJson($url)->assertOk()->assertJsonPath('complete', false)->assertJsonPath('sources.mar', null);
    $this->getJson($url)->assertOk()->assertJsonPath('complete', false);
    Queue::assertPushed(RefreshMymarBookingCount::class, 1);
    Http::assertNothingSent();

    $work = function () {
        $job = Queue::pushed(RefreshMymarBookingCount::class)->last();
        $job->handle(app(MymarPendingBookingCount::class));
        app(UniqueLock::class)->release($job);
    };
    $work();
    $this->getJson($url)->assertJsonPath('sources.mar', 8);
    $this->travel(21)->seconds();
    $this->getJson($url)->assertJsonPath('sources.mar', 8);
    Queue::assertPushed(RefreshMymarBookingCount::class, 2);
    Http::assertSentCount(1);
    app(MymarPendingBookings::class)->invalidate();
    $this->getJson($url)->assertJsonPath('sources.mar', null);
    $work();
    $this->getJson($url)->assertJsonPath('sources.mar', 0)->assertJsonPath('complete', true);
    $this->travel(61)->seconds();
    $this->getJson($url)->assertJsonPath('sources.mar', null);
    $work();
    $this->getJson($url)->assertJsonPath('complete', false);
    Queue::assertPushed(RefreshMymarBookingCount::class, 3);
    Http::assertSentCount(3);
});

it('never substitutes zero or a page length when the MAR counter is unavailable or malformed', function ($response) {
    ($this->enableMar)();
    ($this->operation)();
    Http::fake(fn () => is_array($response) ? Http::response($response) : Http::response('unavailable', $response));
    $this->actingAs($this->actor)->getJson(route('planner.book.counts'))->assertOk()->assertJsonPath('sources.mar', null)
        ->assertJsonPath('total', 1)->assertJsonPath('complete', false);
    $this->getJson(route('planner.book.counts'))->assertOk();
    Http::assertSentCount(1);
    $this->get(route('profile'))->assertOk()->assertSee('total partiel, MAR indisponible');
})->with([
    'old gateway' => [404], 'unavailable' => [503],
    'string count' => [['format' => 'cofrac.mymar-pending-booking-count', 'version' => 1, 'count' => '25']],
    'negative count' => [['format' => 'cofrac.mymar-pending-booking-count', 'version' => 1, 'count' => -1]],
    'personal fields' => [['format' => 'cofrac.mymar-pending-booking-count', 'version' => 1, 'count' => 2, 'clients' => []]],
]);

it('expires the short lived MAR count and invalidates it after a source action', function () {
    ($this->enableMar)();
    Carbon::setTestNow('2026-11-27 12:00:00');
    Http::fakeSequence()->push(['format' => 'cofrac.mymar-pending-booking-count', 'version' => 1, 'count' => 3])
        ->push(['format' => 'cofrac.mymar-pending-booking-count', 'version' => 1, 'count' => 2])
        ->push(['format' => 'cofrac.mymar-pending-booking-count', 'version' => 1, 'count' => 1]);
    $this->actingAs($this->actor)->getJson(route('planner.book.counts'))->assertJsonPath('sources.mar', 3);
    Carbon::setTestNow(now()->addSeconds(31));
    $this->getJson(route('planner.book.counts'))->assertJsonPath('sources.mar', 2);
    app(MymarPendingBookings::class)->invalidate();
    $this->getJson(route('planner.book.counts'))->assertJsonPath('sources.mar', 1);
    Http::assertSentCount(3);
});

it('denies counts to nonplanning accounts before contacting the source', function (int $role, bool $admin, int $status) {
    ($this->enableMar)();
    Http::fake(['*' => Http::response(['format' => 'cofrac.mymar-pending-booking-count', 'version' => 1, 'count' => 0])]);
    $actor = User::factory()->create(['role' => $role, 'admin' => $admin]);
    $this->actingAs($actor)->getJson(route('planner.book.counts'))->assertStatus($status);
    if ($status !== 200) {
        Http::assertNothingSent();
    }
})->with([[0, false, 200], [1, false, 200], [2, true, 200], [2, false, 403], [3, false, 403]]);
