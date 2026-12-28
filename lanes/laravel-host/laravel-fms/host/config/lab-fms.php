<?php

return [
    'nonce' => env('LAB_FMS_NONCE', ''),
    'trace' => env('LAB_FMS_TRACE', ''),
    'trace_bytes' => (int) env('LAB_FMS_TRACE_BYTES', 1048576),
    'trace_records' => (int) env('LAB_FMS_TRACE_RECORDS', 512),
];
