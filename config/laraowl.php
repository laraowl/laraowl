<?php

return [
    'quarantine_days' => max(1, (int) env('LARAOWL_QUARANTINE_DAYS', 7)),
    'flow_per_minute' => max(1, (int) env('LARAOWL_FLOW_PER_MINUTE', 600)),
    'flow_retention_days' => max(1, (int) env('LARAOWL_FLOW_RETENTION_DAYS', 90)),
    'otlp' => ['enabled' => env('LARAOWL_OTLP_TRACES', false), 'per_minute' => (int) env('LARAOWL_OTLP_PER_MINUTE', 120)],
    'intake' => [
        'max_bytes' => (int) env('LARAOWL_INGEST_MAX_BYTES', 8388608),
        'max_records' => (int) env('LARAOWL_INGEST_MAX_RECORDS', 1000),
        'max_depth' => (int) env('LARAOWL_INGEST_MAX_DEPTH', 32),
        'redact_keys' => explode(',', (string) env('LARAOWL_REDACT_FIELDS', '')),
    ],
    'scan_anomalies' => env('LARAOWL_SCAN_ANOMALIES', true),
    'queue_warning_size' => (int) env('LARAOWL_QUEUE_WARNING_SIZE', 500),
    'compress_ingest' => env('LARAOWL_COMPRESS_INGEST', true),
    // Share expensive rolling request reports across workers, independently of dashboard refresh.
    'report_sample_percent' => (int) env('LARAOWL_REPORT_SAMPLE_PERCENT', 0),
    'requests_cache_seconds' => (int) env('LARAOWL_REQUESTS_CACHE_SECONDS', 5),
    'dashboard_cache_seconds' => (int) env('LARAOWL_DASHBOARD_CACHE_SECONDS', 0),
    'dashboard_cache_store' => env('LARAOWL_DASHBOARD_CACHE_STORE', 'redis'),

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxy
    |--------------------------------------------------------------------------
    |
    | Address of the reverse proxy that terminates TLS in front of LaraOwl, or
    | "*" when the application is only reachable through it. Only its
    | X-Forwarded-Proto header is trusted.
    |
    */

    'trusted_proxy' => env('LARAOWL_TRUSTED_PROXY'),

    /*
    |--------------------------------------------------------------------------
    | Repository
    |--------------------------------------------------------------------------
    |
    | The GitHub repository new releases are checked against. Forks that cut
    | their own releases should point this at their own repository.
    |
    */

    'repository' => env('LARAOWL_REPOSITORY', 'laraowl/laraowl'),

    /*
    |--------------------------------------------------------------------------
    | Update Checks
    |--------------------------------------------------------------------------
    |
    | LaraOwl periodically asks the GitHub releases API whether a newer version
    | has been published, and shows a banner to team owners when there is one.
    | Disable this to stop the instance from making outbound requests.
    |
    */

    'update_check' => [
        'enabled' => env('LARAOWL_UPDATE_CHECK', true),
        'cache_ttl' => (int) env('LARAOWL_UPDATE_CHECK_TTL', 21600),
        'timeout' => (int) env('LARAOWL_UPDATE_CHECK_TIMEOUT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Update Binaries
    |--------------------------------------------------------------------------
    |
    | Executables the `laraowl:update` command shells out to. Override these
    | when they are not resolvable on the PATH of the user running the update,
    | for example "/usr/local/bin/composer".
    |
    */

    'binaries' => [
        'git' => env('LARAOWL_GIT_BINARY', 'git'),
        'composer' => env('LARAOWL_COMPOSER_BINARY', 'composer'),
        'npm' => env('LARAOWL_NPM_BINARY', 'npm'),
    ],

];
