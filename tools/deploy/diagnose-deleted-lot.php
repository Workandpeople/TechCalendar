<?php

declare(strict_types=1);

use App\Models\LotImportPreview;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');

try {
    if (PHP_SAPI !== 'cli' || $argc !== 2 || ! preg_match('/^[0-9]{1,9}$/D', $argv[1])
        || ! function_exists('posix_geteuid') || posix_getpwuid(posix_geteuid())['name'] !== 'cofrac2-app'
        || explode('.', gethostname())[0] !== 'ns365601' || ! chdir('/var/www/cofrac2')) {
        throw new RuntimeException('invocation_refused');
    }

    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->afterBootstrapping(LoadConfiguration::class, static function ($app): void {
        $app['config']->set('cache.default', 'array');
    });
    $app->make(Kernel::class)->bootstrap();
    $db = DB::connection();
    if (! $app->isProduction() || ! config('crm.v2_enabled') || $db->getDriverName() !== 'mysql' || $db->getDatabaseName() !== 'cofrac2production') {
        throw new RuntimeException('runtime_refused');
    }

    $pattern = '(^|[^0-9])'.$argv[1].'([^0-9]|$)';
    $db->statement('SET TRANSACTION READ ONLY');
    $db->beginTransaction();
    try {
        $lots = $db->table('lots')->whereRaw('name REGEXP ? OR original_filename REGEXP ?', [$pattern, $pattern])
            ->limit(20)->get(['id', 'name', 'original_filename', 'imported_rows', 'created_at']);
        $imports = $db->table('lot_import_previews')->where('status', LotImportPreview::STATUS_CONFIRMED)
            ->where(fn ($query) => $query->whereRaw('name REGEXP ? OR original_filename REGEXP ?', [$pattern, $pattern]))
            ->latest('id')->limit(20)->get(['name', 'original_filename', 'confirmed_at', 'confirmed_lot_id', 'normalized_rows']);
        $groups = $db->table('dossiers')->whereRaw('legacy_lot_name REGEXP ?', [$pattern])
            ->select(['legacy_lot_name', 'source'])->selectRaw('COUNT(*) AS total, SUM(deleted_at IS NULL) AS actifs')
            ->groupBy('legacy_lot_name', 'source')->orderBy('legacy_lot_name')->orderBy('source')->limit(50)->get();
        $orphans = $db->table('dossiers')->whereNull('deleted_at')->where('source', 'lot')
            ->whereRaw('legacy_lot_name REGEXP ?', [$pattern])
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('lot_appointments')
                ->whereRaw('CAST(lot_appointments.id AS CHAR) = dossiers.source_reference'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('dossier_operations')
                ->leftJoin('appointments', 'appointments.dossier_operation_id', '=', 'dossier_operations.id')
                ->join('lot_appointments', fn ($join) => $join
                    ->on('lot_appointments.dossier_operation_id', '=', 'dossier_operations.id')
                    ->orOn('lot_appointments.appointment_id', '=', 'appointments.id'))
                ->whereColumn('dossier_operations.dossier_id', 'dossiers.id'))
            ->select('legacy_lot_name')->selectRaw('COUNT(*) AS actifs_sans_lot, MIN(id) AS premier_id, MAX(id) AS dernier_id')
            ->groupBy('legacy_lot_name')->orderBy('legacy_lot_name')->limit(50)->get();

        echo json_encode(['lecture_seule' => true, 'lots_existants' => $lots, 'imports_confirmes' => $imports,
            'dossiers_par_nom_exact_et_source' => $groups, 'dossiers_source_lot_sans_lien_restant' => $orphans],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
    } finally {
        $db->rollBack();
    }
} catch (Throwable $exception) {
    $reason = in_array($exception->getMessage(), ['invocation_refused', 'runtime_refused'], true) ? $exception->getMessage() : 'diagnostic_failed';
    file_put_contents('php://stderr', $reason.PHP_EOL);
    exit(1);
}
