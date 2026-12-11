<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\BookingPendingCounts;
use App\Services\Tech\TechnicianIncidentInbox;
use Illuminate\Cache\FileStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

if (PHP_SAPI !== 'cli' || getcwd() !== '/var/www/cofrac2'
    || ! function_exists('posix_geteuid') || posix_geteuid() === 0 || ! is_file('bootstrap/cache/config.php')) {
    fwrite(STDERR, "A lancer depuis le CRM de production, sous son compte applicatif.\n");
    exit(1);
}

$directory = null;
$status = 0;
try {
    umask(0077);
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    Http::preventStrayRequests();
    if (! config('crm.v2_enabled') || DB::connection()->getDriverName() !== 'mysql') {
        throw new RuntimeException('Runtime inattendu.');
    }

    $storeName = config('crm.planning_counter_cache_store', 'file');
    $liveStore = Cache::store($storeName)->getStore();
    if (! $liveStore instanceof FileStore) {
        throw new RuntimeException('Pilote de cache non prevu.');
    }
    $cacheState = [];
    foreach (['booking:v2', 'incidents:billing', 'incidents:planning'] as $scope) {
        $file = $liveStore->path('planning:indicators:v1:'.$scope);
        $expiry = is_file($file) ? @file_get_contents($file, false, null, 0, 10) : false;
        $cacheState[$scope] = $expiry === false ? 'absent' : ((int) $expiry > time() ? 'present' : 'expire');
    }

    $directory = $liveStore->getDirectory().'/planning-audit-'.bin2hex(random_bytes(12));
    if (! mkdir($directory, 0700)) {
        throw new RuntimeException('Stockage de sonde indisponible.');
    }
    config([
        'cache.stores.planning_audit' => ['driver' => 'file', 'path' => $directory, 'lock_path' => $directory],
        'crm.planning_counter_cache_store' => 'planning_audit',
    ]);

    $sql = [];
    DB::listen(static function (QueryExecuted $query) use (&$sql): void {
        $statement = strtolower(str_replace('`', '', $query->sql));
        $scope = match (true) {
            str_contains($statement, 'from technician_incidents') => 'signalements',
            str_contains($statement, 'global_plus_review_pending') => 'rdv_modifies_global_plus',
            str_contains($statement, 'from lots') => 'lots',
            str_contains($statement, 'from dossier_operations') => 'rdv_cofrac',
            str_contains($statement, 'from cache') => 'cache_laravel',
            default => 'autre',
        };
        $sql[$scope][] = $query->time;
    });

    $measure = static function (Closure $count) use (&$sql): array {
        $sql = [];
        $start = hrtime(true);
        $count();
        $milliseconds = (hrtime(true) - $start) / 1e6;

        return [
            'ms' => round($milliseconds, 2),
            'sql' => array_map(static fn (array $times): array => ['appels' => count($times), 'ms' => round(array_sum($times), 2)], $sql),
        ];
    };

    // The local role objects are never authenticated or saved. The transaction rejects business writes.
    $manager = (new User)->forceFill(['role' => 0, 'admin' => false, 'must_change_password' => false]);
    $planner = (new User)->forceFill(['role' => 1, 'admin' => false, 'must_change_password' => false, 'can_manage_billing' => false]);
    DB::statement('SET TRANSACTION READ ONLY');
    $results = DB::transaction(static function () use ($manager, $planner, $measure): array {
        $booking = app(BookingPendingCounts::class);
        $inbox = app(TechnicianIncidentInbox::class);
        $probes = [
            'rdv_a_prendre' => fn (bool $refresh) => $booking->snapshot(refreshMar: false, refreshIndicators: $refresh),
            'signalements_avec_facturation' => fn (bool $refresh) => $inbox->counts($manager, $refresh),
            'signalements_sans_facturation' => fn (bool $refresh) => $inbox->counts($planner, $refresh),
        ];
        $results = [];
        foreach ($probes as $name => $count) {
            for ($sample = 0; $sample < 3; $sample++) {
                $results[$name]['recalcul'][] = $measure(fn () => $count(true));
                $results[$name]['cache_chaud'][] = $measure(fn () => $count(false));
            }
        }

        return $results;
    });
    echo json_encode([
        'mode' => 'php_cli_hors_http',
        'session_store' => config('session.driver'),
        'limiter_store' => config('cache.limiter') ?? config('cache.default'),
        'cache_indicateurs' => $storeName,
        'etat_cache_production_avant_sonde' => $cacheState,
        'ecritures_metier' => false,
        'appels_mar' => false,
        'mesures' => $results,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Sonde interrompue ('.class_basename($exception)."). Aucun detail sensible affiche.\n");
    $status = 1;
} finally {
    if ($directory !== null && is_dir($directory)) {
        File::deleteDirectory($directory);
    }
}
exit($status);
