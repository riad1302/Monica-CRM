<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Feature flag
    |--------------------------------------------------------------------------
    |
    | Master switch for the background contact import system. When disabled,
    | the /api/import routes are not registered and no import jobs are
    | dispatched. This makes the whole feature trivial to roll back.
    |
    */
    'enabled' => env('IMPORT_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Batch size
    |--------------------------------------------------------------------------
    |
    | Number of contact rows processed by a single queued batch job. See
    | ADR-5 in IMPORT_SYSTEM.md for the reasoning behind the default.
    |
    */
    'batch_size' => (int) env('IMPORT_BATCH_SIZE', 50),

    /*
    |--------------------------------------------------------------------------
    | Upload constraints
    |--------------------------------------------------------------------------
    */
    'max_file_size_kb' => (int) env('IMPORT_MAX_FILE_SIZE_KB', 20480), // 20 MB
    'disk' => env('IMPORT_DISK', 'local'),
    'directory' => env('IMPORT_DIRECTORY', 'imports'),

    /*
    |--------------------------------------------------------------------------
    | Recent errors sample
    |--------------------------------------------------------------------------
    |
    | How many of the most recent row errors are kept inline on the
    | import_jobs.errors JSON column for the fast (<50ms) detail endpoint.
    | The full, paginated list lives in the import_job_errors table.
    |
    */
    'error_sample_size' => (int) env('IMPORT_ERROR_SAMPLE_SIZE', 20),

    /*
    |--------------------------------------------------------------------------
    | Idempotency / duplicate detection
    |--------------------------------------------------------------------------
    |
    | When enabled, re-uploading a file with identical content (SHA-256) to the
    | same vault within the window is rejected with 409 and points at the
    | existing import. Set the window to 0 (or disable) to always allow.
    |
    */
    'duplicate_detection' => env('IMPORT_DUPLICATE_DETECTION', true),
    'duplicate_window_minutes' => (int) env('IMPORT_DUPLICATE_WINDOW_MINUTES', 1440),

    /*
    |--------------------------------------------------------------------------
    | Stuck import recovery
    |--------------------------------------------------------------------------
    |
    | An import in "processing" whose last heartbeat is older than this many
    | minutes is considered stuck and will be failed by imports:recover-stuck.
    |
    */
    'stuck_after_minutes' => (int) env('IMPORT_STUCK_AFTER_MINUTES', 30),
];
