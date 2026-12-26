<?php

/*
| Retained for owner/passkey audit records and historical verification.
| The existing environment key preserves deployed owner identity. An empty
| list grants nobody access. The retired voting surface stays unmounted.
*/
return [
    'owners' => array_values(array_filter(array_map(
        'trim', explode(',', (string) env('COUNCIL_OWNERS', '')),
    ))),
    'routes' => ['enabled' => false],
];
