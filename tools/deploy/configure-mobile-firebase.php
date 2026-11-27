<?php

declare(strict_types=1);

// Runs only through the private, revision-pinned operator wrapper.
use App\Services\ApplicationSettings;
use App\Services\FirebaseCloudMessagingService;
use App\Services\Mobile\MobileReviewProvisioner;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

ini_set('display_errors', '0');
try {
    if (PHP_SAPI !== 'cli' || ! in_array($argv[1] ?? '', ['--audit', '--snapshot', '--apply'], true)
        || getcwd() !== '/var/www/cofrac2') {
        throw new RuntimeException('invalid_invocation');
    }
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    if (! $app->environment('production') || ! config('crm.v2_enabled') || config('app.debug')
        || DB::connection()->getDatabaseName() !== 'cofrac2production') {
        throw new RuntimeException('invalid_runtime');
    }
    $keys = ['services.firebase.project_id', 'services.firebase.service_account_path', 'services.firebase.service_account_json', 'crm.mobile_review_user_id'];
    if ($argv[1] === '--snapshot') {
        echo DB::table('application_settings')->whereIn('key', $keys)->get()->toJson().PHP_EOL;
        exit;
    }
    $path = '/var/lib/cofrac2-app/firebase-service-account.json';
    $reviewCreated = false;
    if ($argv[1] === '--apply') {
        if (realpath($path) !== $path || ! is_file($path) || (fileperms($path) & 0777) !== 0600
            || fileowner($path) !== posix_geteuid()) {
            throw new RuntimeException('invalid_private_file');
        }
        $account = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        if (($account['project_id'] ?? '') !== 'techcalendar-f181d' || ($account['type'] ?? '') !== 'service_account'
            || ($account['token_uri'] ?? '') !== 'https://oauth2.googleapis.com/token'
            || ! str_ends_with($account['client_email'] ?? '', '@techcalendar-f181d.iam.gserviceaccount.com')
            || ! openssl_pkey_get_private($account['private_key'] ?? '')) {
            throw new RuntimeException('invalid_account');
        }
        try {
            $reviewCreated = DB::transaction(function () use ($path): bool {
                $settings = app(ApplicationSettings::class);
                // The audit trail uses a null actor for this explicit operator configuration, not a borrowed admin account.
                $settings->forget('services.firebase.service_account_json', null);
                $settings->update(['services.firebase.project_id' => 'techcalendar-f181d', 'services.firebase.service_account_path' => $path], null);
                $reviewPath = '/var/lib/cofrac2-app/mobile-review-account.json';
                if (is_file($reviewPath)) {
                    if (realpath($reviewPath) !== $reviewPath || (fileperms($reviewPath) & 0777) !== 0600 || fileowner($reviewPath) !== posix_geteuid()) {
                        throw new RuntimeException('invalid_review_file');
                    }
                    $review = app(MobileReviewProvisioner::class)->apply(json_decode(file_get_contents($reviewPath), true, 8, JSON_THROW_ON_ERROR));

                    return $review->wasRecentlyCreated;
                }

                return false;
            });
        } finally {
            Cache::forget(ApplicationSettings::CACHE_KEY);
        }
        app(ApplicationSettings::class)->applyToConfig('services.firebase.');
    }
    echo json_encode(['format' => 'cofrac.mobile-firebase-readiness', 'applied' => $argv[1] === '--apply',
        'review_account_created' => $reviewCreated, 'review_mode_configured' => (int) config('crm.mobile_review_user_id') > 0,
        'review_hash_policy_compatible' => config('hashing.driver', 'bcrypt') === 'bcrypt' && (int) config('hashing.bcrypt.rounds', 12) >= 12,
        'firebase_configured' => app(FirebaseCloudMessagingService::class)->isConfigured(),
        'expected_project' => config('services.firebase.project_id') === 'techcalendar-f181d',
        'mobile_tokens_table' => Schema::hasTable('mobile_access_tokens'), 'push_tokens_table' => Schema::hasTable('mobile_push_tokens'),
        'business_writes' => false, 'http_requests' => false, 'messages_sent' => false], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "STOP : configuration mobile non validee ; aucune cle affichee.\n");
    exit(1);
}
