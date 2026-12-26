<?php

return [
    'root' => env('FLABS_ADVISOR_ROOT', storage_path('app/advisor')),
    'showcase_repo' => env('FLABS_ADVISOR_SHOWCASE_REPO', base_path('../px-ui-sandbox')),
    'package_repos' => env('FLABS_ADVISOR_PACKAGE_REPOS', base_path('..')),
    'build_timeout' => (int) env('FLABS_ADVISOR_BUILD_TIMEOUT', 300),
    'build_error_bytes' => (int) env('FLABS_ADVISOR_BUILD_ERROR_BYTES', 1800),
    'timeout' => (int) env('FLABS_ADVISOR_TIMEOUT', 480),
    'request_timeout' => (int) env('FLABS_ADVISOR_REQUEST_TIMEOUT', 120),
    'turn_usd' => (float) env('FLABS_ADVISOR_TURN_USD', 0.50),
    // A test approval is not permission to spend. Filled only after an owner run ruling.
    'paid_approval' => env('FLABS_ADVISOR_PAID_APPROVAL', ''),
    'approval_root' => storage_path('app/advisor-paid-approvals'),
];
