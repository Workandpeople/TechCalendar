<?php

declare(strict_types=1);

use App\Models\DossierDocument;
use App\Services\Crm\CollectedDossierDocuments;
use App\Services\Mymar\MymarActionSettings;
use App\Services\Mymar\MymarDocumentRelay;
use App\Services\Mymar\MymarDocumentSettings;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

ini_set('display_errors', '0');
umask(0077);
$root = '/var/www/cofrac2';
$work = '/var/lib/cofrac2-vps-migration';
$runtime = $work.'/crm-runtime';
$host = 'cofrac.geniuscontrole.com';
$base = 'https://'.$host;

if (PHP_SAPI !== 'cli' || posix_geteuid() !== 0 || explode('.', gethostname())[0] !== 'vps-b1a25297'
    || ! is_file($runtime.'/PREVIEW-READY') || ! hash_equals(hash_file('sha256', $runtime.'/smoke.env'), hash_file('sha256', $root.'/.env'))) {
    exit(2);
}
chdir($root);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (DB::connection()->getDatabaseName() !== 'cofrac2_rehearsal' || DB::selectOne('SELECT DATABASE() AS db')->db !== 'cofrac2_rehearsal') {
    exit(3);
}

$stage = 'initialization';
$id = null;
$email = 'vps-smoke-'.bin2hex(random_bytes(6)).'@example.invalid';
$password = bin2hex(random_bytes(24));
$handle = curl_init();
curl_setopt_array($handle, [
    CURLOPT_RESOLVE => [$host.':443:127.0.0.1'],
    CURLOPT_COOKIEFILE => '',
    CURLOPT_PROXY => '',
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_TIMEOUT => 35,
    CURLOPT_CONNECTTIMEOUT => 3,
]);
$http = static function (string $path, ?array $form = null) use ($handle, $base): array {
    if (! preg_match('~^/(?!/)[\x21-\x7e]+$~D', $path)) {
        throw new RuntimeException('Invalid local path.');
    }
    $buffer = '';
    curl_setopt_array($handle, [
        CURLOPT_URL => $base.$path,
        CURLOPT_HTTPHEADER => ['Accept: */*', 'Origin: '.$base, 'Referer: '.$base.'/login'],
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$buffer): int {
            if (strlen($buffer) + strlen($chunk) > 16_777_216) {
                return 0;
            }
            $buffer .= $chunk;
            return strlen($chunk);
        },
    ]);
    if ($form === null) {
        curl_setopt($handle, CURLOPT_HTTPGET, true);
    } else {
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($form));
    }
    $ok = curl_exec($handle);
    return [$ok, curl_getinfo($handle, CURLINFO_RESPONSE_CODE), curl_getinfo($handle, CURLINFO_CONTENT_TYPE), $buffer];
};
$check = static function (string $label, bool $result, int $status): void {
    printf("%s http=%d ok=%s\n", $label, $status, $result ? 'yes' : 'no');
    if (! $result) {
        throw new RuntimeException;
    }
};

try {
    $stage = 'smoke_account';
    $id = DB::table('users')->insertGetId([
        'email' => $email, 'password' => Hash::make($password), 'first_name' => 'VPS', 'last_name' => 'Migration check',
        'role' => 0, 'admin' => true, 'must_change_password' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $stage = 'login';
    [$ok, $status, , $form] = $http('/login');
    $check('login_form', $ok && $status === 200 && preg_match('/name="_token"\s+value="([^"]+)"/', $form, $csrf) === 1, $status);
    [$ok, $status] = $http('/login', ['_token' => $csrf[1], 'email' => $email, 'password' => $password]);
    $check('login_submission', $ok && $status === 302, $status);
    [$ok, $status, , $profile] = $http('/profile');
    $check('authenticated_session', $ok && $status === 200 && str_contains($profile, $email), $status);

    $stage = 'native_pdf';
    $copies = DossierDocument::query()->whereHas('dossier', fn ($query) => $query->whereNull('deleted_at'))
        ->where('path', 'like', '%.pdf')->whereBetween('size', [8, 4_194_304])->orderByDesc('id')->limit(40)->get(['id', 'path', 'dossier_id']);
    $native = null;
    foreach ($copies as $copy) {
        $path = storage_path('app/private/'.$copy->path);
        if (is_file($path) && is_readable($path)) {
            $native = $copy;
            break;
        }
    }
    if ($native === null) {
        throw new RuntimeException;
    }
    [$ok, $status, $type, $body] = $http('/v2/documents/'.$native->id.'?preview=1');
    $check('native_pdf', $ok && $status === 200 && $type === 'application/pdf' && str_starts_with($body, '%PDF-')
        && hash_equals(hash_file('sha256', storage_path('app/private/'.$native->path)), hash('sha256', $body)), $status);

    $stage = 'archive_pdf';
    $archive = null;
    $service = $app->make(CollectedDossierDocuments::class);
    $rows = DB::table('legacy_records')->join('dossiers', 'dossiers.id', '=', 'legacy_records.dossier_id')
        ->where('source_table', 'dossier_document')->whereNull('hidden_at')->whereNull('dossiers.deleted_at')
        ->orderByDesc('legacy_records.id')->limit(150)->get(['legacy_records.*']);
    foreach ($rows as $record) {
        $candidate = $service->describe($record);
        $relative = json_decode($record->payload, true)['path'] ?? '';
        if ($candidate['previewable'] && is_string($relative) && str_ends_with(strtolower($relative), '.pdf')
            && $candidate['size'] >= 8 && $candidate['size'] <= 4_194_304) {
            $archive = [$record, $candidate];
            break;
        }
    }
    if ($archive === null) {
        throw new RuntimeException;
    }
    [$record, $file] = $archive;
    [$ok, $status, $type, $body] = $http('/v2/dossiers/'.$record->dossier_id.'/documents-collectes/'.$record->source_id.'?preview=1');
    $check('archive_pdf', $ok && $status === 200 && $type === 'application/pdf' && str_starts_with($body, '%PDF-') && strlen($body) === $file['size'], $status);

    $stage = 'mar_demands';
    [$ok, $status, , $body] = $http('/planner/book/mar?refresh=1');
    $pending = json_decode($body, true);
    $check('mar_demand_list', $ok && $status === 200 && ($pending['read_only'] ?? false) === true && ! isset($pending['error']), $status);

    $stage = 'mar_pdf';
    $bindings = array_column($app->make(MymarActionSettings::class)->load()['bindings'], 'cofrac_user_id', 'source_technician_id');
    $token = $app->make(MymarDocumentSettings::class)->relayToken();
    $relay = $app->make(MymarDocumentRelay::class);
    $picked = null;
    foreach (json_decode(file_get_contents($work.'/document-probe-ids.json'), true, 4, JSON_THROW_ON_ERROR) as [$source, $rdv]) {
        if (! isset($bindings[$source])) {
            continue;
        }
        try {
            $catalogue = $relay->catalogue($token, $rdv, $source);
        } catch (Cofrac2\Deploy\Mymar\MymarDocumentFailure $error) {
            if ($error->httpStatus !== 404) {
                throw $error;
            }
            continue;
        }
        foreach ($catalogue['documents'] as $candidate) {
            if ($candidate['bytes'] <= 4_194_304) {
                $picked = [$rdv, $candidate, $bindings[$source]];
                break 2;
            }
        }
    }
    if ($picked === null) {
        throw new RuntimeException;
    }
    [$rdv, $pdf, $tech] = $picked;
    [$ok, $status, $type, $body] = $http('/mar/appointments/'.$rdv.'/documents/'.$pdf['id'].'?technician_id='.$tech);
    $check('mar_pdf', $ok && $status === 200 && $type === 'application/pdf' && str_starts_with($body, '%PDF-') && strlen($body) === $pdf['bytes'], $status);
    file_put_contents($runtime.'/SMOKE-VERIFIED', gmdate(DATE_ATOM)."\n");
    echo "Production data unchanged; temporary account used only in rehearsal.\n";
} catch (Throwable $error) {
    fwrite(STDERR, sprintf("Smoke test refused at %s (%s %s:%d).\n", $stage, $error::class, basename($error->getFile()), $error->getLine()));
    $failure = true;
} finally {
    if ($id !== null) {
        DB::table('sessions')->where('user_id', $id)->delete();
        DB::table('users')->where('id', $id)->where('email', $email)->delete();
    }
}
exit(isset($failure) ? 1 : 0);
