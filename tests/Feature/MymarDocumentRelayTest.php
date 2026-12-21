<?php

use App\Models\User;
use App\Services\Mymar\MymarActionSettings;
use App\Services\Mymar\MymarDocumentSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    $this->tech = User::factory()->create(['role' => 2, 'admin' => false]);
    $this->token = str_repeat('abcde123', 8);
    $this->mock(MymarDocumentSettings::class, function ($mock) {
        $mock->shouldReceive('relayToken')->andReturn($this->token);
        $mock->shouldNotReceive('load');
    });
    $this->mock(MymarActionSettings::class, fn ($mock) => $mock->shouldReceive('load')->andReturn([
        'bindings' => [['source_technician_id' => 41, 'cofrac_user_id' => $this->tech->id]],
    ]));
    Http::preventStrayRequests();
    $this->url = 'http://127.0.0.1:19849/v1/documents/41/555';
    $this->catalogue = ['format' => 'cofrac.mymar-document-catalogue', 'version' => 1, 'rdv_id' => 555, 'technician_id' => 41,
        'documents' => [['id' => 5, 'name' => 'Facture travaux', 'kind' => 'invoice', 'bytes' => 20, 'inserted_at' => null]]];
});

it('rechecks the catalogue and streams only the requested document through the authenticated tunnel', function () {
    $pdf = "%PDF-1.4\nfixture\n%%EOF\n";
    Http::fake([
        $this->url => Http::response($this->catalogue, 200, ['Content-Type' => 'application/json']),
        $this->url.'/5' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf', 'X-Mymar-Document-Bytes' => strlen($pdf)]),
    ]);

    $response = $this->actingAs($this->tech)->get(route('mymar.documents.download', [555, 5]))
        ->assertOk()->assertHeader('Content-Length', (string) strlen($pdf));
    expect($response->streamedContent())->toBe($pdf);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => $request->url() === $this->url.'/5'
        && $request->method() === 'GET' && $request->hasHeader('Authorization', 'Bearer '.$this->token));
});

it('does not contact the relay for an unmapped technician', function () {
    $other = User::factory()->create(['role' => 2, 'admin' => false]);
    $this->actingAs($other)->get(route('mymar.documents.index', [555]))->assertNotFound();
    Http::assertNothingSent();
});

it('rejects a catalogue returned for another technician', function () {
    $catalogue = [...$this->catalogue, 'technician_id' => 42];
    Http::fake([$this->url => Http::response($catalogue, 200, ['Content-Type' => 'application/json'])]);
    $this->actingAs($this->tech)->get(route('mymar.documents.index', [555]))->assertStatus(503);
});

it('handles source denial and outage without disclosing source details', function (int $upstream, int $status) {
    Http::fake([$this->url => Http::response('private error canary', $upstream)]);
    $this->actingAs($this->tech)->get(route('mymar.documents.index', [555]))
        ->assertStatus($status)->assertDontSee('private error canary');
})->with([[404, 404], [403, 503], [503, 503], [302, 503]]);
