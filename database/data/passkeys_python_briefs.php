<?php

declare(strict_types=1);

/*
 * The Python leg of the `passkeys` benchmark: passkeys-python-v1
 * (App\Lab\Passkeys\PasskeysRunner, backend `python`). The same scenarios and the same
 * checks as the Laravel and Node legs, with fancy-passkeys from PyPI
 * (fancy-passkeys-py) as the server. Every check applies to Python; none is left out.
 *
 * Kept OUT of passkeys_briefs.php on purpose: migration 2026_11_13_001000 drafts AND
 * approves every brief in that file it has not seen, and this one is a draft that
 * waits for a person. Zero paid: the one lane is the scripted reference
 * `passkeys-v1`, run with --review-policy=checks.
 */

$structural = <<<'TXT'
Every scenario runs in a real browser against a real PYTHON host (the standard library's threaded HTTP server with the fancy-passkeys package, the fancy-passkeys-py repo, and its SQLite stores), and is judged from what the browser, the server and the authenticator each recorded. The checks are those of the Laravel and Node legs, all of them.
- register then sign in at an https origin (https://passkeys.test:<port>, trusted by SPKI pin) and at http://lab.localhost:<port>: registration answers 201 for the credential the authenticator holds, the server lists it, and a sign-in with it answers 200 and opens a session for the account holder; both assertions carry the page's own origin.
- the passkey manager surface shows a newly enrolled passkey once the enrolment resolved, with onEnroll written as the UI package's README writes it; the server's own list is the control.
- a replayed assertion (the exact body the browser sent, sent again) is refused as challenge_not_found, the same assertion under a fresh challenge is refused, and neither opens a session. The host keeps one ceremony session for the browser across sign-in, so the replay is refused because its challenge was used and not because the session changed.
- a wrong-origin assertion (signed at http://evil.lab.localhost, the same RP ID) reaches the server and is refused with a 4xx and no session; the code it answers is recorded.
- a cloned credential (the same key, its counter reset below the stored one) is refused with the redacted verification_failed (401) under the default reject policy, and the server flags it as cloned in its list.
- management, through the package's own list and delete handlers: a second passkey is enrolled and both are listed; revoking one is staged for confirmation, the server then lists only the other, the revoked one can no longer sign in and the other still can.
- an IP-literal origin (http://127.0.0.1) is refused: the browser sends no assertion from it, and a backend configured with an IP-literal relying party never issues ceremony options. A host that crashes instead of refusing fails this check.
- the run records the commit of each passkey package it loaded: fancy-passkeys-py from the functions its requests ran, in both host processes (the https one and the localhost one), each source file checked against the installed package; fancy-passkeys-ui from the browser's coverage. A run that cannot prove which Python code ran fails and credits nothing.
TXT;

return [
    [
        'slug' => 'passkeys-python-v1',
        'backend' => 'python',
        'title' => 'Passkeys: a Python app with fancy-passkeys, signed in from a browser',
        'brief' => 'A Python app (the standard library\'s HTTP server with fancy-passkeys) lets its users enrol passkeys and sign in with them from a browser app built with @particle-academy/fancy-passkeys-ui. Drive it in a headless browser with a virtual WebAuthn authenticator: register then sign in at an https origin and at http://*.localhost, refuse an IP-literal origin, refuse a wrong-origin assertion, handle a replayed and a cloned-counter assertion as the package intends, and list and revoke passkeys.',
        'structural' => $structural,
        'semantic' => 'A scripted browser with a virtual authenticator: no semantic verdict applies. The structural checks are the whole judgement.',
    ],
];
