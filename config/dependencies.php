<?php

return [
    'enabled' => env('LARAOWL_DEPENDENCY_MONITORING', true),
    'sync' => env('LARAOWL_ADVISORY_SYNC', true),
    'ttl' => max(24, (int) env('LARAOWL_INVENTORY_TTL_HOURS', 48)),
    'alert_level' => env('LARAOWL_DEPENDENCY_ALERT_LEVEL', 'high'),
    'medium' => env('LARAOWL_MEDIUM_DEPENDENCY_ISSUES', false),
];
