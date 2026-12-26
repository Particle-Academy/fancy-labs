<?php

declare(strict_types=1);

/*
| flabs' overrides for particle-academy/fancy-passkeys. Everything not set
| here (the relying party, the cache, the table) comes from the package's own
| config (Laravel merges it under these keys). The relying party is the lab's
| own origin: PASSKEYS_RP_ID and PASSKEYS_ORIGINS default to APP_URL's host and
| APP_URL (https://flabs.gen).
|
| The lab uses passkeys for ONE thing: the owner's step-up before a Change
| Council owner action (App\Lab\Owner). It has no sign-in.
*/
return [
    'policy' => [
        // Owner actions are the human at the device confirming: ask for it.
        'user_verification' => env('PASSKEYS_USER_VERIFICATION', 'required'),
        'resident_key' => env('PASSKEYS_RESIDENT_KEY', 'preferred'),
        'attestation' => 'none',
        'timeout_ms' => (int) env('PASSKEYS_TIMEOUT_MS', 60000),
        'challenge_ttl' => (int) env('PASSKEYS_CHALLENGE_TTL', 300),
        // ES256 and RS256 only. fancy-passkeys 0.2.1 offers EdDSA (-8) first,
        // but its web-auth validator verifies only ES256 and RS256, so an
        // authenticator that picks EdDSA enrols and then can never sign
        // (found by the lab's `passkeys` benchmark, 2026-11-13). Fixed in
        // fancy-passkeys-php 5a3315f, confirmed by the benchmark (run 594
        // signed in with Ed25519 keys), but UNRELEASED: the lab itself still
        // runs 0.2.1 from composer.lock. Delete this line once the lock takes
        // the release that carries the fix; the package default is [-8, -7, -257].
        'algorithms' => [-7, -257],
        'counter_policy' => 'reject',
    ],

    'routes' => [
        // None of the package's four routes: `login` would be a sign-in path
        // for a lab that has none, and enrolment must go through the step-up
        // gate (App\Http\Controllers\OwnerPasskeysController), never around it.
        'enabled' => false,
        'prefix' => 'passkeys',
        'middleware' => ['web'],
        'auth_middleware' => ['auth'],
        'limiter' => null,
    ],
];
