<?php

return [
    // The run's data directory: site.json, written by the lab. Unset outside a run.
    'data' => env('KIT_SITE_DATA'),
    'probe' => (bool) env('KIT_SITE_LAB_PROBE', false),
];
