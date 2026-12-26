<?php

declare(strict_types=1);

/*
 * Briefs for the `passkeys` benchmark (App\Lab\Passkeys\PasskeysRunner).
 *
 * The use case the three passkey packages exist for: an app lets its users
 * enrol passkeys and sign in with them. A browser app built with
 * @particle-academy/fancy-passkeys-ui talks to a backend built with one of the
 * two server packages, and is driven in the sidecar's headless browser with
 * Chromium's virtual WebAuthn authenticator. One brief per backend:
 *
 *   laravel  the starter kit with particle-academy/fancy-passkeys (PHP)
 *   node     a node:http app with @particle-academy/fancy-passkeys
 *
 * Both run the same scenarios (lanes/passkeys/driver.mjs) and the same checks
 * (App\Lab\Passkeys\PasskeysChecks). Zero paid: no model is involved, so the
 * one lane is the scripted reference `passkeys-v1`, run with
 * --review-policy=checks.
 *
 * The words are what is approved, and they are written before anything runs.
 */

$structural = <<<'TXT'
Every scenario runs in a real browser against a real backend, and is judged from what the browser, the server and the authenticator each recorded.
- register then sign in at an https origin (https://passkeys.test:<port>, trusted by SPKI pin) and at http://lab.localhost:<port>: registration answers 201 for the credential the authenticator holds, the server lists it, and a sign-in with it answers 200 and opens a session for the account holder; both assertions carry the page's own origin.
- the passkey manager surface shows a newly enrolled passkey once the enrolment resolved, with onEnroll written as the UI package's README writes it; the server's own list is the control.
- a replayed assertion (the exact body the browser sent, sent again) is refused as challenge_not_found, the same assertion under a fresh challenge is refused, and neither opens a session.
- a wrong-origin assertion (signed at http://evil.lab.localhost, the same RP ID) reaches the server and is refused with a 4xx and no session; the code it answers is recorded.
- a cloned credential (the same key, its counter reset below the stored one) is refused with the redacted verification_failed (401) under the default reject policy, and the server flags it as cloned in its list.
- management: a second passkey is enrolled and both are listed; revoking one is staged for confirmation, the server then lists only the other, the revoked one can no longer sign in and the other still can.
- an IP-literal origin (http://127.0.0.1) is refused: the browser sends no assertion from it, and a backend configured with an IP-literal relying party never issues ceremony options (refused at boot, or on first use, which is recorded).
- the run records the commit of each passkey package it loaded.
TXT;

$semantic = 'A scripted browser with a virtual authenticator: no semantic verdict applies. The structural checks are the whole judgement.';

return [
    [
        'slug' => 'passkeys-laravel-v1',
        'backend' => 'laravel',
        'title' => 'Passkeys: a Laravel app with fancy-passkeys, signed in from a browser',
        'brief' => 'A Laravel app (the starter kit, with particle-academy/fancy-passkeys) lets its users enrol passkeys and sign in with them from a browser app built with @particle-academy/fancy-passkeys-ui. Drive it in a headless browser with a virtual WebAuthn authenticator: register then sign in at an https origin and at http://*.localhost, refuse an IP-literal origin, refuse a wrong-origin assertion, handle a replayed and a cloned-counter assertion as the package intends, and list and revoke passkeys.',
        'structural' => $structural,
        'semantic' => $semantic,
    ],
    [
        'slug' => 'passkeys-node-v1',
        'backend' => 'node',
        'title' => 'Passkeys: a Node app with fancy-passkeys, signed in from a browser',
        'brief' => 'A node:http app with @particle-academy/fancy-passkeys lets its users enrol passkeys and sign in with them from a browser app built with @particle-academy/fancy-passkeys-ui. Drive it in a headless browser with a virtual WebAuthn authenticator: register then sign in at an https origin and at http://*.localhost, refuse an IP-literal origin, refuse a wrong-origin assertion, handle a replayed and a cloned-counter assertion as the package intends, and list and revoke passkeys.',
        'structural' => $structural,
        'semantic' => $semantic,
    ],
];
