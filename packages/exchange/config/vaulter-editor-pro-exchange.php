<?php

declare(strict_types=1);

return [
    // Supported exchange document formats.
    'formats' => ['docx'],

    // Default OOXML compatibility profile used when the caller omits profile_id.
    'default_profile' => 'discussions',

    // Allowed OOXML compatibility profiles.
    'profiles' => ['standard', 'discussions', 'legacy-discussions', 'revisions', 'strict-ooxml'],

    // Maximum byte sizes accepted on import upload/blob read and export artifact write.
    'max_import_bytes' => 50 * 1024 * 1024,
    'max_export_bytes' => 50 * 1024 * 1024,

    // ZIP quotas checked before any entry is parsed: entry count, per-entry and total uncompressed bytes,
    // compression ratio (zip-bomb guard) and the size of each .rels part.
    'zip' => [
        'max_entries' => 2_000,
        'max_entry_bytes' => 50 * 1024 * 1024,
        'max_total_bytes' => 150 * 1024 * 1024,
        'max_ratio' => 100,
        'max_rels_bytes' => 256 * 1024,
    ],

    // Worker lease TTL, job/idempotency retention, and automatic queue dispatch.
    // The effective lease lasts at least 10 seconds beyond the queue timeout.
    'lease_seconds' => 60,
    'max_attempts' => 5,
    'job_retention_seconds' => 7 * 86_400,
    'auto_dispatch' => true,
    'queue_connection' => env('VAULTER_EXCHANGE_QUEUE_CONNECTION'),
    'queue_name' => env('VAULTER_EXCHANGE_QUEUE', 'default'),

    // Node.js runtime bridge for @vaulter/editor-pro-docx.
    'node_binary' => env('VAULTER_DOCX_NODE_BIN', 'node'),
    'cli_path' => env('VAULTER_DOCX_CLI_PATH', dirname(__DIR__, 2).'/docx/dist/cli.js'),
    'runtime_timeout_seconds' => 30,
    'runtime_response_bytes' => 50 * 1024 * 1024,
    'node_heap_mb' => 512,
    'persistent_worker' => env('VAULTER_DOCX_PERSISTENT_WORKER', false),

    // Opt-in pilot boundary: restrict DOCX import registration and apply to snapshot write mode.
    'pilot_snapshot_only' => false,
];
