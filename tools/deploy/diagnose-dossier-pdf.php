<?php

declare(strict_types=1);

use App\Models\Dossier;
use App\Models\User;
use App\Services\Crm\ClientAccess;
use App\Services\Crm\CollectedDossierDocuments;
use App\Services\Crm\DossierLinkedDocuments;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Metadata and bounded local PDF checks only. Run as cofrac2-app on the production host. */
function pdfProbe(string $path): array
{
    static $filesChecked = 0;
    $stream = fopen($path, 'rb');
    if ($stream === false) {
        return ['readable' => false];
    }
    try {
        $size = fstat($stream)['size'];
        $head = fread($stream, 1024);
        $tail = fseek($stream, max(0, $size - 4096)) === 0 ? stream_get_contents($stream, 4096) : false;
        $pdfHeader = is_string($head) && preg_match('/%PDF-\d\.\d/', $head) === 1;
        $pdfEof = is_string($tail) && str_contains($tail, '%%EOF');
        $deepCheck = $size <= 30 * 1024 * 1024 && $filesChecked++ < 6;
        $check = 'not_available';
        if ($pdfHeader && is_executable('/usr/bin/qpdf') && is_executable('/usr/bin/timeout')) {
            $check = 'skipped_limit';
            if ($deepCheck) {
                $process = proc_open(['/usr/bin/timeout', '--kill-after=2', '8', '/usr/bin/qpdf', '--check', $path],
                    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
                $check = match (is_resource($process) ? proc_close($process) : -1) {
                    0 => 'ok', 2 => 'error_or_encrypted', 3 => 'warnings', 124, 137 => 'timeout', default => 'unavailable',
                };
            }
        }

        return ['readable' => true, 'bytes' => $size, 'pdf_header' => $pdfHeader, 'eof_near_end' => $pdfEof,
            'structure_check' => $check, 'sha256' => $deepCheck ? hash_file('sha256', $path) : null];
    } finally {
        fclose($stream);
    }
}

function probeLocalPdf(string $path, string $prefix): array
{
    $disk = Storage::disk('local');
    $root = realpath($disk->path($prefix));
    $resolved = realpath($disk->path($path));
    if (! str_starts_with($path, $prefix.'/') || ! $root || ! $resolved || ! str_starts_with($resolved, $root.'/')
        || ! is_file($resolved) || ! is_readable($resolved)) {
        return ['readable' => false];
    }

    return pdfProbe($resolved);
}

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
set_error_handler(static fn (int $severity) => throw new RuntimeException('pdf_probe_io'));
try {
    if (PHP_SAPI !== 'cli' || $argc !== 3 || ! ctype_digit($argv[1]) || ! ctype_digit($argv[2])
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
    $db->statement('SET TRANSACTION READ ONLY');
    $db->beginTransaction();
    try {
        $actor = User::findOrFail((int) $argv[2]);
        $dossier = Dossier::findOrFail((int) $argv[1]);
        $access = app(ClientAccess::class);
        if (! $access->viewDossier($actor, $dossier) || ! $access->allows($actor, 'documents')) {
            throw new RuntimeException('portal_permissions_refused');
        }
        $items = [];
        $native = $dossier->documents()->where($access->audienceColumn($actor), true)
            ->where('mime_type', 'application/pdf')->orderByRaw('CASE WHEN document_type = ? THEN 0 ELSE 1 END', ['report'])
            ->orderByDesc('id')->limit(8)->get(['id', 'document_type', 'path', 'size']);
        foreach ($native as $row) {
            $result = probeLocalPdf($row->path, 'crm/dossiers/'.$dossier->id);
            $items[] = ['source' => 'native', 'id' => $row->id, 'report' => $row->document_type === 'report',
                'matches_recorded_size' => isset($result['bytes'], $row->size) ? $result['bytes'] === (int) $row->size : null, ...$result];
        }
        $archived = $access->filterLegacyDocuments(DB::table('legacy_records')->where('source_table', 'dossier_document')
            ->where('dossier_id', $dossier->id), $actor)->orderByDesc('source_id')->limit(40)->get();
        $archive = app(CollectedDossierDocuments::class);
        $checked = 0;
        foreach ($archived as $row) {
            $payload = json_decode($row->payload, true) ?: [];
            $path = $payload['path'] ?? null;
            if (! is_string($path) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'pdf') {
                continue;
            }
            try {
                $result = pdfProbe($archive->download($actor, $dossier, (int) $row->source_id)->getFile()->getPathname());
            } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
                $result = ['readable' => false];
            }
            $items[] = ['source' => 'archive', 'id' => $row->source_id,
                'report' => filled($payload['reference_controle'] ?? null) || ($payload['document_type'] ?? null) === 'report', ...$result];
            if (++$checked >= 8) {
                break;
            }
        }
        $lot = app(DossierLinkedDocuments::class)->query($actor, $dossier)->where('mime', 'application/pdf')
            ->where('disk', 'local')->orderByDesc('id')->limit(8)->get(['id', 'lot_appointment_id', 'path', 'size']);
        foreach ($lot as $row) {
            $result = probeLocalPdf($row->path, 'lot-appointment-documents/'.$row->lot_appointment_id);
            $items[] = ['source' => 'lot', 'id' => $row->id,
                'matches_recorded_size' => isset($result['bytes'], $row->size) ? $result['bytes'] === (int) $row->size : null, ...$result];
        }
    } finally {
        $db->rollBack();
    }
    echo json_encode(['dossier_id' => $dossier->id, 'read_only' => true, 'pdf_sample' => $items], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Diagnostic interrompu : '.($error instanceof RuntimeException && in_array($error->getMessage(), [
        'invocation_refused', 'runtime_refused', 'portal_permissions_refused', 'pdf_probe_io',
    ], true) ? $error->getMessage() : class_basename($error)).PHP_EOL);
    exit(1);
}
