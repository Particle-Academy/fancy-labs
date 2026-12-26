<?php

declare(strict_types=1);

/*
 * Briefs for the `cowork` benchmark (App\Lab\Cowork\CoworkRunner).
 *
 * These approved words remain frozen. The current server defaults to
 * fancy-sockets; each run records its actual server and presence route.
 * Changing these definition values requires a separate approved amendment.
 *
 * The use case CC-fancy-0037's packages exist for: several people share one
 * live UI through intents, never the DOM, under the host's own identity,
 * membership and policy. Two headless browser peers run a browser app built
 * with @particle-academy/agent-integrations (the co-work client) and
 * @particle-academy/fancy-query (the socket), against the starter kit with
 * particle-academy/fancy-cowork and Laravel Reverb.
 *
 * Zero paid: no model is involved, so the one lane is the scripted reference
 * `cowork-v1`, run with --review-policy=checks. The words are what is
 * approved, and they are written before anything runs.
 *
 * cowork-laravel-v1 is APPROVED, therefore frozen, and run 703 is the evidence for
 * published certificates (agent-integrations 0.60.0, fancy-cowork-php 0.1.0,
 * fancy-query 0.10.0), so its words stay exactly as approved: they describe the
 * Reverb host it ran against. cowork-laravel-v2 is the same benchmark over Genie's
 * WebSockets service after the owner refused laravel/reverb and
 * pusher/pusher-php-server (q_63a8ab0c); the `cowork` benchmark names v2 only.
 */

$structural = <<<'TXT'
Every scenario runs in two real headless browser peers against a real Laravel host (the starter kit with particle-academy/fancy-cowork) and a real Laravel Reverb server, over the real presence channel. It is judged from what each peer's page, session state and captured websocket frames showed, and what the server answered.
- nothing works until configured: with no host contract bound, starting a session, joining one, sending an intent and channel auth are each refused 403 cowork.unconfigured.identity, no session is created, and `php artisan cowork:doctor` exits non-zero naming identify, members, authorize and config.
- consent: under `none` a second peer joins at once and neither page shows the session indicator; under `notify` it joins at once and both pages show it; under `accept` its join is refused 403 cowork.consent.pending until the subject consents, then it joins. In each, the subject sees the second peer arrive over the channel.
- ranked control (admin rank 10, user rank 1, idleMs 3000): the admin's field write lands in the user's page; while the admin is active the user's REAL keystrokes and clicks (trusted browser input) never reach the page and send nothing to the server, while the user's pointer movement still registers; the page carries data-cowork-blocked="ranked"; typing 400 ms before the hand-back is still blocked and typing 400 ms after it lands, the block spans idleMs from the admin's action (within 250 ms), and the admin's next write blocks the user again.
- follow, drive and independent views: a follower's page tracks its leader's visit and stops after unfollowing; under baton control a driver's write into another's view is refused 409 cowork.denied.control and does not land until the owner grants control, a peer without the drive ability is refused 403 cowork.denied.authorize, and after the grant the write lands; peers on different routes see no cursor of each other, and on a shared route they do.
- masked fields: what one peer types into a password field and a card-number field never appears in any websocket frame either peer sent or received, in any /cowork request body, or in the other peer's page; the other peer sees only that the field is active; an unmasked field's value does appear on the captured wire (the capture's control).
- middleware denials, answered by the server: an off-origin visit 422 cowork.denied.origin, an oversize field 413 cowork.denied.size, an intent over a configured limit of 3 intents a second 429 cowork.denied.rate (the limit is configurable; the default 10 a second is out of reach of the single-threaded PHP server the host runs on, about 7 requests a second), and a host middleware refusal 403 lab.host-refused; a plain intent is allowed.
- the run records the commit of each co-work package it loaded.
TXT;

$structuralGenie = <<<'TXT'
Every scenario runs in two real headless browser peers against a real Laravel host (the starter kit with particle-academy/fancy-cowork, publishing with its own fancy-pusher driver) and Genie's real WebSockets service, over the real presence channel. It is judged from what each peer's page, session state and captured websocket frames showed, and what the server answered.
- nothing works until configured: with no host contract bound, starting a session, joining one, sending an intent and channel auth are each refused 403 cowork.unconfigured.identity, no session is created, and `php artisan cowork:doctor` exits non-zero naming identify, members, authorize and config.
- consent: under `none` a second peer joins at once and neither page shows the session indicator; under `notify` it joins at once and both pages show it; under `accept` its join is refused 403 cowork.consent.pending until the subject consents, then it joins. In each, the subject sees the second peer arrive over the channel.
- ranked control (admin rank 10, user rank 1, idleMs 3000): the admin's field write lands in the user's page; while the admin is active the user's REAL keystrokes and clicks (trusted browser input) never reach the page and send nothing to the server, while the user's pointer movement still registers; the page carries data-cowork-blocked="ranked"; typing 400 ms before the hand-back is still blocked and typing 400 ms after it lands, the block spans idleMs from the moment the admin's write reached the user's page (within 250 ms), and the admin's next write blocks the user again.
- follow, drive and independent views: a follower's page tracks its leader's visit and stops after unfollowing; under baton control a driver's write into another's view is refused 409 cowork.denied.control and does not land until the owner grants control, a peer without the drive ability is refused 403 cowork.denied.authorize, and after the grant the write lands; peers on different routes see no cursor of each other, and on a shared route they do; cursors and field activity travel THROUGH THE SERVER as presence intents (presenceRouting server, because the shared socket service does not stamp a whisper's sender), and over 20 single cursor moves every one arrives and the p95 from the sending page's move to the other page showing it is at most 2500 ms.
- masked fields: what one peer types into a password field and a card-number field never appears in any websocket frame either peer sent or received, in any /cowork request body, or in the other peer's page; the other peer sees only that the field is active (through the server); the wire is judged once the sender's queue has drained; an unmasked field's value does appear on the captured wire (the capture's control).
- middleware denials, answered by the server: an off-origin visit 422 cowork.denied.origin, an oversize field 413 cowork.denied.size, an app intent over a configured limit of 2 a minute 429 cowork.denied.rate (limits are configurable; a per-second one is out of reach because each publish to the remote service costs about a second), and a host middleware refusal 403 lab.host-refused; a plain intent is allowed.
- the run records the commit of each co-work package it loaded.
TXT;

$structuralMirrored = $structuralGenie."\n".<<<'TXT'
- Mirrored co-work, as a consumer builds it: the page uses useCoworkSession with self, config, authorize and sharedFields as INLINE objects rebuilt on every render (re-rendered at least every 250 ms), presenceRouting server, bindCoworkDom bound once the session is ready, ranked control with scope session (admin rank 2, user rank 1, as a rank FUNCTION on the client and a map on the server, idleMs 3000), and data-co-handle="composer" on the shared field. The admin is ref admin acting for bob; bob is ref bob.
- mutual follow on the same route: each peer follows the other while both are on the same route; both follows are allowed, and each page lists the other peer, on that route, with the follow recorded.
- shared field, textarea and contenteditable, both ways under server routing: what one peer types into the composer (a textarea in one page variant, a contenteditable in the other) is applied on the other peer's page, in each direction, while the receiver's composer is not focused; the FINAL typed value is posted and accepted (202) and is the value the other page shows.
- session-scope ranking through the real client: within 1 s of the admin's write, bob's REAL keystrokes into the composer do not reach his page, his page carries data-cowork-blocked="ranked", and no field intent from bob is accepted (202) by the server while the block holds.
- inline objects rebuilt every render: across the whole mirrored scenario neither page restarts its session (no presence-channel unsubscribe, no member_removed for a peer that stayed), and the checks above hold with the objects rebuilt.
- an early-joined channel: the later peer joins its presence channel at least 1 s before its transport attaches, and its page still lists the peer that was there first.
- late join seen without a reload: when bob joins about 1 s after the admin, BOTH pages show both people (the indicator reads 2 people) within 10 s, with no reload.
- starter leaves, then the session expires (plan section 11, Live presence and expiry): with presence.idleMs configured to 6000 and endWhenStarterLeaves true, and the client heartbeat at 2000 ms, closing the starter's browser ends the session: within idleMs plus 20 s the server's re-sync answers state ended (reason starter-left) and the remaining page no longer lists the starter.
TXT;

return [
    [
        'slug' => 'cowork-laravel-v1',
        'backend' => 'laravel',
        'title' => 'Co-work: two people share one live UI over Laravel and Reverb',
        'brief' => 'A Laravel app (the starter kit, with particle-academy/fancy-cowork and Laravel Reverb) lets two people share live UI through @particle-academy/agent-integrations, with @particle-academy/fancy-query as the socket. Drive two headless browser peers: nothing works until the host binds its contracts; consent none, notify and accept behave as configured; under ranked control the lower-ranked person\'s real keyboard and clicks are blocked while the higher rank is active and handed back at idleMs; follow, drive and independent views behave as configured; masked field values never leave the browser; and the server refuses off-origin, oversize, rate-exceeding and host-refused intents with their reasons.',
        'structural' => $structural,
        'semantic' => 'Two scripted browser peers: no semantic verdict applies. The structural checks are the whole judgement.',
    ],
    [
        'slug' => 'cowork-laravel-v2',
        'backend' => 'laravel',
        'title' => 'Co-work: two people share one live UI over Laravel and Genie WebSockets',
        'brief' => 'A Laravel app (the starter kit, with particle-academy/fancy-cowork publishing over Genie\'s WebSockets service) lets two people share live UI through @particle-academy/agent-integrations, with @particle-academy/fancy-query as the socket. Drive two headless browser peers: nothing works until the host binds its contracts; consent none, notify and accept behave as configured; under ranked control the lower-ranked person\'s real keyboard and clicks are blocked while the higher rank is active and handed back at idleMs; follow, drive and independent views behave as configured; masked field values never leave the browser; and the server refuses off-origin, oversize, rate-exceeding and host-refused intents with their reasons.',
        'structural' => $structuralGenie,
        'semantic' => 'Two scripted browser peers: no semantic verdict applies. The structural checks are the whole judgement.',
        // The DRAFT amendment (migration 2026_11_15_000100_amend_cowork_v2_mirrored): the
        // words above are the approved revision and stay until a person approves it.
        'amendment' => [
            'brief' => 'A Laravel app (the starter kit, with particle-academy/fancy-cowork publishing over Genie\'s WebSockets service) lets two people share live UI through @particle-academy/agent-integrations, with @particle-academy/fancy-query as the socket. Drive two headless browser peers: nothing works until the host binds its contracts; consent none, notify and accept behave as configured; under ranked control the lower-ranked person\'s real keyboard and clicks are blocked while the higher rank is active and handed back at idleMs; follow, drive and independent views behave as configured; masked field values never leave the browser; the server refuses off-origin, oversize, rate-exceeding and host-refused intents with their reasons; and Mirrored set-up (mutual follow on one route, a shared composer under server routing, session-scope ranking, inline objects rebuilt every render, an early-joined channel, a late join, and a starter who leaves) behaves as the contract says.',
            'structural' => $structuralMirrored,
            'reason' => 'A consumer reported four mirrored co-work bugs (shared field never applied, a lower rank not blocked, a late join unseen until reload, an abandoned session left live) in a set-up the benchmark did not exercise: useCoworkSession with inline objects, sharedFields, bindCoworkDom, session-scope ranking with a rank function, mutual follow on one route, a channel joined before the transport attaches, under server presence routing. A side-path reproduction on 2026-11-15 (fancy-cowork 0.3.0, agent-integrations 0.63.0, Genie WebSockets, headless) reproduced bugs 1 to 4; the root of 1 to 3 is the early-joined channel losing the existing members. These paths become named checks; every existing check is kept; the expiry check is drafted against plan section 11, Live presence and expiry, which the next fancy-cowork release implements.',
        ],
    ],
];
