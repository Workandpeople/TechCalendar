<?php

use App\Models\User;
use App\Services\RequestPerformanceCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->captureDirectory = sys_get_temp_dir().'/crm-capture-'.Str::uuid();
    File::makeDirectory($this->captureDirectory, 0700);
    config([
        'crm.v2_enabled' => true,
        'app.performance_capture_path' => $this->captureDirectory.'/results.jsonl',
        'cache.stores.file.path' => $this->captureDirectory.'/cache',
        'cache.stores.file.lock_path' => $this->captureDirectory.'/cache',
    ]);
    Route::get('/measure-test/{dossier}', function () {
        DB::select('SELECT 1');

        return response()->json(['sensitive' => 'secret-response-payload'], 422);
    })->name('measure-test.show');
    $this->capture = app(RequestPerformanceCapture::class);
});

afterEach(function () {
    File::deleteDirectory($this->captureDirectory);
});

it('collects actual calls during the window without request or response data', function () {
    $url = '/measure-test/private-customer-id?search=secret-query-string';
    $this->actingAs(User::factory()->create(['admin' => true]));
    $this->getJson($url)->assertUnprocessable();
    expect($this->capture->report())->toBeNull();
    $this->post(route('admin.performance.start'))->assertRedirect(route('admin.performance.index'));
    $this->getJson($url)->assertUnprocessable();
    $this->post(route('admin.performance.start'))->assertSessionHas('status', 'Une capture est déjà en cours.');
    $this->getJson($url)->assertUnprocessable();

    $this->get(route('admin.performance.index'))->assertOk()->assertSee('measure-test.show')
        ->assertSee('422 × 2')->assertSee('Rapports Genius · 100 lignes (appel JSON)')
        ->assertDontSee('private-customer-id')->assertDontSee('secret-query-string');
    $raw = File::get(config('app.performance_capture_path'));
    expect($raw)->not->toContain('private-customer-id', 'secret-query-string', 'secret-response-payload', 'admin.performance.');

    $this->delete(route('admin.performance.stop'))->assertRedirect(route('admin.performance.index'));
    $this->getJson($url)->assertUnprocessable();
    $report = $this->capture->report();
    expect($report['active'])->toBeFalse()->and($report['total'])->toBe(2)
        ->and($report['routes'][0]['type'])->toBe('JSON')->and($report['routes'][0]['statuses'])->toBe([422 => 2]);
});

it('expires automatically and never adds samples to a new run with an old id', function () {
    $this->capture->start();
    $oldId = $this->capture->activeId();
    $this->travel(RequestPerformanceCapture::MINUTES + 1)->minutes();
    $this->getJson('/measure-test/17')->assertUnprocessable();
    expect($this->capture->report()['active'])->toBeFalse()->and($this->capture->report()['total'])->toBe(0);

    $this->capture->start();
    $this->capture->record($oldId, ['method' => 'GET', 'route' => 'old.request']);
    expect($this->capture->report()['total'])->toBe(0);
});

it('distinguishes actual hits from misses and forced recalculations on both planning counters', function () {
    $this->actingAs(User::factory()->create(['role' => 0, 'admin' => true]));
    $this->capture->start();
    $poll = ['X-Planning-Count-Mode' => 'poll'];

    foreach (['planner.book.counts', 'planner.incidents.counts'] as $name) {
        $url = route($name);
        $this->getJson($url, $poll)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson($url, $poll)->assertOk();
        $this->getJson($url)->assertOk();
    }

    $rows = collect($this->capture->report()['planning_counters'])->keyBy(fn ($row) => $row['route'].':'.$row['cache']);
    expect($rows)->toHaveCount(6);
    foreach (['planner.book.counts', 'planner.incidents.counts'] as $name) {
        expect($rows[$name.':hit']['count'])->toBe(1)
            ->and($rows[$name.':hit']['avg_phases'])->toHaveKeys(['counter', 'counter_sql', 'cache_read'])
            ->and($rows[$name.':hit']['avg_phases'])->not->toHaveKey('cache_write')
            ->and($rows[$name.':miss']['avg_phases'])->toHaveKeys(['cache_read', 'cache_write'])
            ->and($rows[$name.':forced']['avg_phases'])->toHaveKey('cache_write')
            ->and($rows[$name.':forced']['avg_phases'])->not->toHaveKey('cache_read');
    }
    expect($rows['planner.book.counts:hit']['avg_phases'])->toHaveKey('mar')->not->toHaveKey('lots')
        ->and($rows['planner.incidents.counts:hit']['avg_phases'])->not->toHaveKeys(['incidents', 'global_plus'])
        ->and($rows['planner.incidents.counts:miss']['avg_phases'])->toHaveKeys(['incidents', 'global_plus']);
    $this->get(route('admin.performance.index'))->assertOk()
        ->assertSee('Compteurs du planning par état du cache')
        ->assertSee('Cache utilisé')->assertSee('Cache absent ou expiré')->assertSee('Recalcul demandé')->assertSee('Hors compteur');
});

it('does not grow beyond its storage budget', function () {
    $this->capture->start();
    $path = config('app.performance_capture_path');
    $file = fopen($path, 'r+');
    ftruncate($file, RequestPerformanceCapture::MAX_BYTES - 1);
    fclose($file);
    $this->getJson('/measure-test/18')->assertUnprocessable();

    expect(filesize($path))->toBe(RequestPerformanceCapture::MAX_BYTES - 1)
        ->and($this->capture->report()['full'])->toBeTrue();
});

it('does not expose results or controls to an ordinary manager', function () {
    $this->get(route('admin.performance.index'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create(['role' => 0, 'admin' => false]));
    $this->get(route('admin.performance.index'))->assertForbidden();
    $this->post(route('admin.performance.start'))->assertForbidden();
    $this->delete(route('admin.performance.stop'))->assertForbidden();
    expect($this->capture->report())->toBeNull();
});

it('offers only repeatable GET pages in the quick test', function () {
    Queue::fake();
    Mail::fake();
    $this->actingAs(User::factory()->create(['role' => 0, 'admin' => true]));
    $response = $this->get(route('admin.performance.index'))->assertOk();
    $probes = $response->viewData('probes');
    expect($probes)->toHaveCount(6);
    DB::enableQueryLog();
    foreach ($probes as [, $name, $parameters, $json]) {
        $this->get(route($name, $parameters), ['Accept' => $json ? 'application/json' : 'text/html'])->assertOk();
    }

    expect(collect(DB::getQueryLog())->filter(fn ($query) => preg_match('/^\s*(insert|delete|update|replace)\b/i', $query['query'])))->toBeEmpty();
    Queue::assertNothingPushed();
    Mail::assertNothingSent();
});

it('still serves business requests if the capture cannot write to disk', function () {
    config(['app.performance_capture_path' => $this->captureDirectory.'/missing/test.jsonl']);
    $this->actingAs(User::factory()->create(['admin' => true]))->post(route('admin.performance.start'))
        ->assertSessionHasErrors('capture');
    $this->getJson('/measure-test/19')->assertUnprocessable();
});
