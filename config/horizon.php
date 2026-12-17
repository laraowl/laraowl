<?php

// Horizon merges these environment overrides with its packaged supervisor defaults.
return [
    'trim' => [
        'recent' => max(1, (int) env('LARAOWL_JOB_HISTORY_MINUTES', 5)),
        'completed' => max(1, (int) env('LARAOWL_JOB_HISTORY_MINUTES', 5)),
        'pending' => 60,
        'recent_failed' => 1440,
        'failed' => 10080,
        'monitored' => 10080,
    ],
    'environments' => [
        'production' => [
            'supervisor-1' => [
                'maxProcesses' => max(1, (int) env('LARAOWL_MAX_WORKERS', 10)),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
        ],
        'local' => [
            'supervisor-1' => [
                'maxProcesses' => max(1, (int) env('LARAOWL_MAX_WORKERS', 3)),
            ],
        ],
    ],
];
