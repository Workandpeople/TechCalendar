<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\CapceeDelivery;
use App\Models\Dossier;
use App\Models\DossierActivity;
use App\Models\DossierOperation;
use App\Models\DossierSms;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\LotImportPreview;
use App\Services\Crm\DossierMailDelivery;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');

try {
    $intent = $argv[1] ?? '';
    $apply = $intent === '--apply=LOT-327:315:19055-19369';
    if (PHP_SAPI !== 'cli' || $argc !== 2 || (! $apply && $intent !== '--preview')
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

    if (! $apply) {
        $db->statement('SET TRANSACTION READ ONLY');
    }
    $result = $db->transaction(function () use ($apply): array {
        $name = 'LOT 327';
        $ids = range(19055, 19369);
        $filename = '327.xlsx';
        $import = LotImportPreview::query()->where('status', LotImportPreview::STATUS_CONFIRMED)
            ->where('name', $name)->where('original_filename', $filename)->when($apply, fn ($query) => $query->lockForUpdate())
            ->get(['id', 'confirmed_at', 'confirmed_lot_id', 'normalized_rows']);
        if ($import->count() !== 1 || $import->first()->confirmed_lot_id !== null
            || (int) $import->first()->normalized_rows !== count($ids)
            || (string) $import->first()->confirmed_at !== '2026-12-03 17:33:46'
            || Lot::query()->where('name', $name)->orWhere('original_filename', $filename)->exists()) {
            throw new RuntimeException('import_scope_changed');
        }

        $dossiers = Dossier::withTrashed()->whereKey($ids)->orderBy('id')->when($apply, fn ($query) => $query->lockForUpdate())
            ->get(['id', 'source', 'source_reference', 'legacy_lot_name', 'deleted_at']);
        if ($dossiers->modelKeys() !== $ids || $dossiers->contains(fn (Dossier $dossier) => $dossier->source !== 'lot'
            || $dossier->legacy_lot_name !== $name || ! ctype_digit((string) $dossier->source_reference))
            || $dossiers->pluck('source_reference')->unique()->count() !== count($ids)
            || Dossier::withTrashed()->where('legacy_lot_name', $name)->whereKeyNot($ids)->exists()) {
            throw new RuntimeException('dossier_scope_changed');
        }

        $operations = DossierOperation::query()->whereIn('dossier_id', $ids)->with('dossier:id,source_reference')
            ->orderBy('id')->when($apply, fn ($query) => $query->lockForUpdate())
            ->get(['id', 'dossier_id', 'source', 'source_reference']);
        if ($operations->count() !== count($ids) || $operations->pluck('dossier_id')->unique()->count() !== count($ids)
            || $operations->contains(fn (DossierOperation $operation) => $operation->source !== 'lot'
                || (string) $operation->source_reference !== (string) $operation->dossier?->source_reference)) {
            throw new RuntimeException('operation_scope_changed');
        }
        $operationIds = $operations->modelKeys();
        $appointments = Appointment::withTrashed()->whereIn('dossier_operation_id', $operationIds);
        if (LotAppointment::query()->whereKey($dossiers->pluck('source_reference')->map(fn ($id) => (int) $id)->all())
            ->orWhereIn('dossier_operation_id', $operationIds)->orWhereIn('appointment_id', (clone $appointments)->select('id'))->exists()) {
            throw new RuntimeException('existing_lot_link');
        }

        $active = $dossiers->reject(fn (Dossier $dossier) => $dossier->trashed())->count();
        $activeAppointments = Appointment::query()->whereIn('dossier_operation_id', $operationIds);
        $visits = (clone $activeAppointments)->count();
        $pending = [
            'capcee' => CapceeDelivery::whereHas('report.operation', fn ($query) => $query->whereIn('dossier_id', $ids))
                ->whereIn('status', ['queued', 'processing', 'review'])->count(),
            'sms' => DossierSms::whereIn('dossier_id', $ids)->whereIn('status', ['queued', 'sending'])->count(),
            'mail' => DossierActivity::query()->whereIn('dossier_id', $ids)->whereIn('kind', DossierMailDelivery::KINDS)
                ->whereIn('changed_fields->delivery_status', ['queued', 'sending', 'unknown'])->count(),
            'rdv_mar' => (clone $activeAppointments)->whereIn('external_source', ['mar', 'mymar'])->count(),
        ];
        $result = ['lecture_seule' => ! $apply, 'lot' => $name, 'dossiers_cibles' => count($ids), 'dossiers_actifs_avant' => $active,
            'rdv_actifs_avant' => $visits, 'blocages' => $pending, 'dossiers_supprimes' => 0, 'rdv_supprimes' => 0];
        if (! $apply || ($active === 0 && $visits === 0)) {
            return $result;
        }
        if ($active !== count($ids) || array_sum($pending) !== 0) {
            throw new RuntimeException('cleanup_blocked_run_preview');
        }

        $now = now();
        $updated = Dossier::query()->whereKey($ids)->update([
            'deleted_at' => $now, 'deleted_by' => null, 'deletion_source' => 'native', 'version' => DB::raw('version + 1'),
        ]);
        if ($updated !== count($ids)) {
            throw new RuntimeException('dossier_scope_changed');
        }
        DossierActivity::query()->insert(array_map(fn (int $id) => [
            'dossier_id' => $id, 'author_id' => null, 'kind' => 'dossier_deleted',
            'body' => 'Suppression via maintenance des dossiers orphelins du LOT 327. Documents, historique et facturation conservés.',
            'changed_fields' => json_encode(['deleted' => true, 'action' => 'deleted_lot_cleanup', 'lot' => $name], JSON_THROW_ON_ERROR),
            'client_visible' => false, 'delegataire_visible' => false, 'created_at' => $now, 'updated_at' => $now,
        ], $ids));
        $deletedVisits = $activeAppointments->delete();
        if ($deletedVisits !== $visits) {
            throw new RuntimeException('appointment_scope_changed');
        }

        return [...$result, 'dossiers_supprimes' => $updated, 'rdv_supprimes' => $deletedVisits];
    });
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $exception) {
    $reason = $exception instanceof RuntimeException && preg_match('/^[a-z_]+$/D', $exception->getMessage())
        ? $exception->getMessage() : 'cleanup_failed';
    file_put_contents('php://stderr', $reason.PHP_EOL);
    exit(1);
}
