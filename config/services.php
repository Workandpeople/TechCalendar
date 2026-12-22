<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'maps_provider' => env('CRM_MAP_PROVIDER', 'mapbox'),

    'mapbox' => [
        'token' => env('MAPBOX_TOKEN'),
    ],

    'smsfactor' => [
        'enabled' => (bool) env('SMSFACTOR_ENABLED', false),
        'mode' => env('SMSFACTOR_MODE', 'simulate'),
        'base_url' => 'https://api.smsfactor.com',
        'token' => env('SMSFACTOR_API_TOKEN'),
        'sender' => env('SMSFACTOR_SENDER', ''),
        'timeout' => (int) env('SMSFACTOR_TIMEOUT', 20),
        'connect_timeout' => (int) env('SMSFACTOR_CONNECT_TIMEOUT', 5),
        'queue_connection' => env('SMSFACTOR_QUEUE_CONNECTION', 'database'),
        'queue' => env('SMSFACTOR_QUEUE', 'default'),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
        'timeout' => env('OPENAI_TIMEOUT', 75),
        'connect_timeout' => env('OPENAI_CONNECT_TIMEOUT', 10),
        'import_chunk_size' => env('OPENAI_IMPORT_CHUNK_SIZE', 10),
    ],

    'firebase' => [
        'project_id' => env('FIREBASE_PROJECT_ID'),
        'service_account_path' => env('FIREBASE_SERVICE_ACCOUNT_PATH'),
        'service_account_json' => env('FIREBASE_SERVICE_ACCOUNT_JSON'),
    ],

    'coffrac' => [
        'api_url' => env('COFFRAC_API_URL'),
        'api_token' => env('COFFRAC_API_TOKEN'),
        'timeout' => env('COFFRAC_API_TIMEOUT', 45),
        'upload_timeout' => env('COFFRAC_API_UPLOAD_TIMEOUT', 60),
        'connect_timeout' => env('COFFRAC_API_CONNECT_TIMEOUT', 5),
        'page_size' => env('COFFRAC_API_PAGE_SIZE', 100),
        'placed_page_size' => env('COFFRAC_API_PLACED_PAGE_SIZE', 100),
        'pending_page_size' => env('COFFRAC_API_PENDING_PAGE_SIZE', 100),
        'incremental_overlap_minutes' => env('COFFRAC_INCREMENTAL_OVERLAP_MINUTES', 10),
        'placed_sync_past_years' => env('COFFRAC_PLACED_SYNC_PAST_YEARS', 1),
        'placed_sync_future_months' => env('COFFRAC_PLACED_SYNC_FUTURE_MONTHS', 2),
        'sync_stale_minutes' => env('COFFRAC_SYNC_STALE_MINUTES', 45),
        'ignored_references' => array_values(array_filter(array_map(
            static fn (string $reference): string => trim($reference),
            explode(',', (string) env('COFFRAC_IGNORED_REFERENCES', '')),
        ))),
    ],

    'global_plus' => [
        'pdftotext' => env('GLOBAL_PLUS_PDFTOTEXT', PHP_OS_FAMILY === 'Darwin' ? '/opt/homebrew/bin/pdftotext' : '/usr/bin/pdftotext'),
        'contact_controller_email' => env('GLOBAL_PLUS_CONTACT_CONTROLLER_EMAIL', 'samuel.controleur@geniuscontrole.fr'),
        'api_url' => env('GLOBAL_PLUS_API_URL', 'https://cee-api.test.globalplus.fr'),
        'api_key' => env('GLOBAL_PLUS_API_KEY'),
        'bureau_id' => env('GLOBAL_PLUS_BUREAU_ID', 1035),
        'timeout' => env('GLOBAL_PLUS_API_TIMEOUT', 45),
        'upload_timeout' => env('GLOBAL_PLUS_API_UPLOAD_TIMEOUT', 90),
        'connect_timeout' => env('GLOBAL_PLUS_API_CONNECT_TIMEOUT', 5),
    ],

];
