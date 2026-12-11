<?php

return [
    'v2_enabled' => (bool) env('CRM_V2_ENABLED', false),
    'planning_counter_cache_store' => env('PLANNING_COUNTER_CACHE_STORE', env('CACHE_STORE') === 'array' ? 'array' : 'file'),
    'mobile_review_user_id' => (int) env('MOBILE_REVIEW_USER_ID', 0),
    'collected_documents_root' => env('CRM_COLLECTED_DOCUMENTS_ROOT', storage_path('app/private/coffrac-documents')),
    'collected_documents_manifest' => env('CRM_COLLECTED_DOCUMENTS_MANIFEST', storage_path('app/private/coffrac-documents-selection/documents.list0')),
];
