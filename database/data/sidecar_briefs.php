<?php

declare(strict_types=1);

/*
 * Briefs for the `sidecar-auth` benchmark (App\Lab\Sidecar\SidecarRunner).
 *
 * The use case fancy-service-token exists for: a Laravel app calls its own
 * sidecar over loopback, signing every call with
 * particle-academy/fancy-service-token, and the sidecar verifies each call with
 * its own leg of the package BEFORE reading the body. One brief per sidecar
 * runtime, each run against a real process:
 *
 *   python  a FastAPI app with fancy-service-token's ServiceTokenMiddleware
 *   node    a bare node:http app with @particle-academy/fancy-service-token's middleware
 *
 * Both run the same scenarios (lanes/sidecar/host-driver.php) and the same
 * checks (App\Lab\Sidecar\SidecarChecks). Zero paid: no model is involved, so
 * the one lane is the scripted reference `sidecar-v1`, run with
 * --review-policy=checks.
 *
 * The words are what is approved, and they are written before anything runs.
 */

$structural = <<<'TXT'
Every scenario sends exactly one request and the sidecar records exactly one event for it.
- valid: 200; the sidecar's handler returns the request id the incoming Laravel request carried, the sidecar's own log has a line with that id, and the handler read the whole body (the positive control for the body counter).
- unsafe-request-id: 200; the unsafe incoming id is replaced by a UUID, never forwarded.
- missing, tampered, wrong-audience, expired, replayed: 401 with reason missing, bad_signature, wrong_audience, expired and replayed respectively in WWW-Authenticate as FancyServiceToken error="<reason>". The JSON body contains exactly the Fancy error envelope {error, message, requestId}: error is service_token_refused, message is nonempty, and requestId is safe; the body has no reason member. The response has Cache-Control no-store. The sidecar handler never ran and NO body byte had reached the application when the response started, although every request carried a body; the sidecar log names the refusal reason.
- rotation: a token signed with the previous key is accepted while the previous key is inside its grace window; after accept_until, a held previous-key token and a freshly signed one are both refused as bad_signature, and the current key is accepted before and after.
- no secret and no token appears in any response, log or file the run captured (searched for every token sent, its payload and signature parts, and every key in hex, base64 and base64url).
- the run records the commit of each fancy-service-token leg it loaded.
TXT;

$semantic = 'A scripted sidecar caller: no semantic verdict applies. The structural checks are the whole judgement.';

return [
    [
        'slug' => 'sidecar-auth-python-v1',
        'sidecar' => 'python',
        'title' => 'Sidecar auth: a Laravel app calls its FastAPI sidecar with service tokens',
        'brief' => 'A Laravel app (the starter kit, with particle-academy/fancy-service-token) calls its Python sidecar over loopback with Http::withServiceToken(). The sidecar is a FastAPI app verifying every call with fancy-service-token\'s ServiceTokenMiddleware. Run the valid call, the five refusals (missing, tampered, wrong audience, expired, replayed), an unsafe incoming request id and a key rotation across its grace window, and prove each refusal happened before the sidecar read the body.',
        'structural' => $structural,
        'semantic' => $semantic,
    ],
    [
        'slug' => 'sidecar-auth-node-v1',
        'sidecar' => 'node',
        'title' => 'Sidecar auth: a Laravel app calls its node:http sidecar with service tokens',
        'brief' => 'A Laravel app (the starter kit, with particle-academy/fancy-service-token) calls its Node sidecar over loopback with Http::withServiceToken(). The sidecar is a bare node:http app verifying every call with @particle-academy/fancy-service-token\'s middleware, mounted before anything reads the body. Run the valid call, the five refusals (missing, tampered, wrong audience, expired, replayed), an unsafe incoming request id and a key rotation across its grace window, and prove each refusal happened before the sidecar read the body.',
        'structural' => $structural,
        'semantic' => $semantic,
    ],
];
