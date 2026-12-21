<?php

use App\Models\Dossier;
use App\Models\User;
use App\Services\Crm\DossierRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['role' => 0, 'admin' => false]));
});

it('shows the outcome for each operation on the report list and its filtered fragments', function () {
    $dossier = Dossier::create(['reference' => 'MULTI-OUTCOME', 'address' => '1 rue du Test', 'city' => 'Lyon']);
    foreach (['satisfactory', 'unsatisfactory', 'unverifiable', null] as $outcome) {
        $dossier->operations()->create()->forceFill(['legacy_status' => 'RAPPORT GENIUS', 'control_outcome' => $outcome])->save();
    }

    $url = route('v2.dossiers.index', ['status' => 'report']);
    $this->get($url)->assertOk()->assertSeeInOrder(['Satisfaisant', 'Non satisfaisant', 'Inaccessible / non vérifiable', 'Avis non renseigné']);
    $html = $this->getJson($url)->assertOk()->json('results');
    expect(substr_count($html, 'data-report-outcome'))->toBe(3)
        ->and($html)->toContain('data-report-outcome="satisfactory"', 'data-report-outcome="unsatisfactory"', 'data-report-outcome="unverifiable"')
        ->and(substr_count($html, 'class="gc-report-outcome-icon"'))->toBe(3);
});

it('uses only an explicit archived report for a dossier with one operation', function () {
    foreach ([1, 2] as $count) {
        $dossier = Dossier::create(['reference' => "ARCH-REPORT-$count", 'address' => '1 rue du Test', 'city' => 'Lyon']);
        for ($index = 0; $index < $count; $index++) {
            $dossier->operations()->create()->forceFill(['legacy_status' => 'RAPPORT GENIUS'])->save();
        }
        foreach ([
            [['document_type' => 'report', 'status' => 'non satisfaisant'], null],
            [['document_type' => 'free', 'status' => 'satisfaisant'], null],
            [['document_type' => 'report', 'status' => 'satisfaisant'], now()],
        ] as $index => [$payload, $hidden]) {
            DB::table('legacy_records')->insert(['source_table' => 'dossier_document', 'source_id' => $count * 10 + $index,
                'dossier_id' => $dossier->id, 'payload' => json_encode($payload), 'hidden_at' => $hidden]);
        }
    }

    $url = route('v2.dossiers.index', ['status' => 'report']);
    $html = $this->getJson($url)->assertOk()->json('results');
    expect(substr_count($html, 'data-report-outcome="unsatisfactory"'))->toBe(1)
        ->and(substr_count($html, 'Avis non renseigné'))->toBe(2)
        ->and($html)->not->toContain('data-report-outcome="satisfactory"');
});

it('keeps comment bodies out of the report list and loads only the three latest allowed comments on demand', function () {
    $dossier = Dossier::create(['reference' => 'LAZY-REPORT', 'first_name' => 'Client', 'last_name' => 'Test',
        'address' => '1 rue du Test', 'city' => 'Lyon']);
    $dossier->operations()->create()->forceFill(['legacy_status' => 'RAPPORT GENIUS', 'control_outcome' => 'satisfactory'])->save();
    foreach (['commentaire ancien', 'commentaire deux', 'commentaire trois', 'commentaire privé <script>'] as $body) {
        $dossier->activities()->create(['kind' => 'comment', 'body' => $body, 'author_id' => auth()->id(),
            'changed_fields' => ['is_private' => true]]);
    }
    $dossier->activities()->create(['kind' => 'comment', 'body' => 'commentaire masqué', 'hidden_at' => now()]);

    $url = route('v2.dossiers.comments.preview', $dossier, false);
    $html = $this->getJson(route('v2.dossiers.index', ['status' => 'report', 'per_page' => 100]))->assertOk()->json('results');
    expect($html)->toContain('data-dossier-comments-url="'.$url.'"', 'Voir les 4 commentaires', 'Satisfaisant')
        ->not->toContain('commentaire deux', 'commentaire privé', 'commentaire masqué', 'data-dossier-comments-content');
    $preview = $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('preview');
    expect($preview)->toContain('commentaire privé', 'commentaire trois', 'commentaire deux')
        ->not->toContain('<script>', 'commentaire ancien', 'commentaire masqué');

    $entry = app(DossierRegistry::class)->search(auth()->user(), ['status' => 'report'])->first();
    expect($entry->relationLoaded('comments'))->toBeFalse()
        ->and($entry->relationLoaded('latestStatusChange'))->toBeTrue();

    $technician = User::factory()->create(['role' => 2, 'admin' => false]);
    $this->actingAs($technician)->getJson($url)->assertForbidden();
});
