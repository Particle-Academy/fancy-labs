<?php

declare(strict_types=1);

/*
| The `http-guard` benchmark (App\Lab\HttpGuard): request guards checked before
| the body is parsed, and one error envelope, over a real Laravel host
| (particle-academy/fancy-http-guard) and a real FastAPI host (fancy-http-guard
| on PyPI), with the npm normaliser (@particle-academy/fancy-http-errors) run
| over what both really sent. The contract is fancy-conformance
| suites/http/SPEC.md (CC-fancy-0031); the scenarios are its rows
| (lanes/http-guard/scenarios.json). The structural text is what
| App\Lab\HttpGuard\HttpGuardChecks checks, step by step; keep the two in step.
|
| The words are what is approved, and they are written before anything runs.
*/

$structural = <<<'TXT'
The same 31 requests, fancy-conformance http/request-guards rows sent byte for byte over a socket, go to a real Laravel host (the starter kit with particle-academy/fancy-http-guard, installed as its guide says, in debug mode) and a real FastAPI host (fancy-http-guard installed on the app, in debug mode), each behind the lab's own small HTTP server that counts the body bytes the application pulled. Then @particle-academy/fancy-http-errors, imported in Node as a consumer imports it, normalises every response both hosts sent.
- guard-verdicts: every guard row gets the spec's answer on both hosts: a pass reaches the application with the identical bytes; a declared oversize body is a 413 with the limit (name, max, and actual when declared); a 20-digit length a 413 without actual; a malformed Content-Length a 400; an over-long chunked body a 413 without actual; NaN, Infinity and 1e999 are not_finite at their field paths, in document order; too deep and too long are refused at the container's path with their limit; broken JSON and invalid UTF-8 are a 400 malformed_body.
- refused-unread: a declared oversize body and a malformed length are refused with NOT ONE body byte pulled by the application; an over-long body without a length is refused after at most maxBodyBytes + 1 bytes plus one 16-byte transport chunk; and, as the positive control, every passing request pulled its whole body.
- envelope-schema: every error response is application/json and validates against the spec's envelope.schema.json.
- request-id: every response, passes included, carries the request-id header; a generated id is a lowercase UUID v4, distinct per response; an inbound id is reused only when trusted and well formed; the header name is the configured one; every envelope's requestId equals the header.
- validation-errors: every 422, and only a 422, carries errors (at least one item), its error is validation_failed, its message is the single item's or "{n} fields need attention.", and it has no top-level field.
- no-exception-text: every 5xx not declared public carries exactly the fixed sentence for its status with "quote reference {requestId}", and nothing the application raised (SQL errors, addresses, an exception's message) appears anywhere in any response, headers included.
- retry-after: retryAfter is present exactly when Retry-After is delta-seconds, and equal to it.
- renderer-verdicts: every renderer row gets the spec's envelope on both hosts (a 4xx keeps the app's sanitised sentence, a 404 with none gets the default, a 429 its template, framework validation a 422 list, a public 503 its own sentence and retry, a public error with a malformed code a 500), and a returned Inertia 409 is passed through untouched.
- cross-host-parity: for every request, Laravel and FastAPI answer with the same status, the same envelope once each response's own request id is set aside, the same Retry-After and the same media type.
- normaliser-laravel and normaliser-fastapi: the npm normaliser turns every real response into SPEC section 6's {status, code, sentence, fields, retryAfter, requestId}, and a pass into null.
- versions: the run records the version of each of the three packages it loaded, and loads all three.
TXT;

$semantic = 'Scripted requests to two real hosts and a scripted normaliser: no semantic verdict applies. The structural checks are the whole judgement.';

return [
    [
        'slug' => 'http-guard-envelope-v1',
        'title' => 'fancy-http-guard: request guards and one error envelope over Laravel and FastAPI, normalised by fancy-http-errors',
        'brief' => 'A Laravel app and a FastAPI app each install their fancy-http-guard as its guide says. The same hostile requests go to both over a real socket: bodies declared larger than the route allows, lengths that are not lengths, bodies with no length that run long, NaN and 1e999 and deep nesting and over-long lists in JSON, broken JSON, inbound request ids trusted and not; and routes that raise what apps raise (a 410 with a sentence, a bare 404, a 503 naming a database host, a crash quoting SQL, a 429 with Retry-After, validation, a public 503, an Inertia 409). Check each guard refuses before reading the body it refuses, every error is the one envelope with the response\'s request id, no 5xx leaks what was raised, both hosts answer the same, and @particle-academy/fancy-http-errors turns every real response into the sentence and fields the spec says.',
        'structural' => $structural,
        'semantic' => $semantic,
    ],
];
