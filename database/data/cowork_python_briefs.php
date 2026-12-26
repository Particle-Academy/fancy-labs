<?php

declare(strict_types=1);

/*
 * The Python leg of the `cowork` benchmark: cowork-python-v1 (App\Lab\Cowork\CoworkRunner,
 * backend `python`). The same scenarios and the same checks as cowork-node-v1, with
 * fancy-cowork from PyPI (fancy-cowork-py) as the server. Every check applies to
 * Python; none is left out.
 *
 * The approved definition below remains frozen. The current server defaults
 * to fancy-sockets, and each run records the server and presence route it used.
 *
 * Kept OUT of cowork_briefs.php on purpose: migration 2026_11_14_000100 drafts AND
 * approves every brief in that file it has not seen, and this one is a draft that
 * waits for a person. Zero paid: the one lane is the scripted reference `cowork-v1`,
 * run with --review-policy=checks.
 */

$structural = <<<'TXT'
Every scenario runs in two real headless browser peers against a real PYTHON host (the standard library's threaded HTTP server with the fancy-cowork package, the fancy-cowork-py repo, and its memory store) and Genie's real WebSockets service, over the real presence channel. The package publishes with its own PusherPublisher and signs channel auth with its own PusherApp; the host adds its contracts, its routes and, through the publisher's documented connect option, the TLS connection to the service (chain and host name verified; Python 3.13's extra strictness is off because the service's local certificate has no Authority Key Identifier). The run is judged from what each peer's page, session state and captured websocket frames showed, and what the server answered. The checks are those of the Laravel and Node legs, all of them.
- nothing works until configured: with no host contract bound, starting a session, joining one, sending an intent and channel auth are each refused 403 cowork.unconfigured.identity, no session is created, and the package's doctor() (the host's `--doctor`) exits non-zero naming identify, members, authorize and config.
- consent: under `none` a second peer joins at once and neither page shows the session indicator; under `notify` it joins at once and both pages show it; under `accept` its join is refused 403 cowork.consent.pending until the subject consents, then it joins. In each, the subject sees the second peer arrive over the channel.
- ranked control (admin rank 10, user rank 1, idleMs 3000): the admin's field write lands in the user's page; while the admin is active the user's REAL keystrokes and clicks (trusted browser input) never reach the page and send nothing to the server, while the user's pointer movement still registers; the page carries data-cowork-blocked="ranked"; typing 400 ms before the hand-back is still blocked and typing 400 ms after it lands, the block spans idleMs from the moment the admin's write reached the user's page (within 250 ms), and the admin's next write blocks the user again.
- follow, drive and independent views: a follower's page tracks its leader's visit and stops after unfollowing; under baton control a driver's write into another's view is refused 409 cowork.denied.control and does not land until the owner grants control, a peer without the drive ability is refused 403 cowork.denied.authorize, and after the grant the write lands; peers on different routes see no cursor of each other, and on a shared route they do; cursors and field activity travel THROUGH THE SERVER as presence intents (presenceRouting server, because the shared socket service does not stamp a whisper's sender), and over 20 single cursor moves every one arrives and the p95 from the sending page's move to the other page showing it is at most 2500 ms.
- masked fields: what one peer types into a password field and a card-number field never appears in any websocket frame either peer sent or received, in any /cowork request body, or in the other peer's page; the other peer sees only that the field is active (through the server); the wire is judged once the sender's queue has drained; an unmasked field's value does appear on the captured wire (the capture's control).
- middleware denials, answered by the server: an off-origin visit 422 cowork.denied.origin, an oversize field 413 cowork.denied.size, an app intent over a configured limit of 2 a minute 429 cowork.denied.rate, and a host middleware refusal 403 lab.host-refused; a plain intent is allowed.
- Mirrored co-work, as a consumer builds it: the page uses useCoworkSession with self, config, authorize and sharedFields as INLINE objects rebuilt on every render (re-rendered at least every 250 ms), presenceRouting server, bindCoworkDom bound once the session is ready, ranked control with scope session (admin rank 2, user rank 1, as a rank FUNCTION on the client and a map on the server, idleMs 3000), and data-co-handle="composer" on the shared field. The admin is ref admin acting for bob; bob is ref bob.
- mutual follow on the same route: each peer follows the other while both are on the same route; both follows are allowed, and each page lists the other peer, on that route, with the follow recorded.
- shared field, textarea and contenteditable, both ways under server routing: what one peer types into the composer (a textarea in one page variant, a contenteditable in the other) is applied on the other peer's page, in each direction, while the receiver's composer is not focused; the FINAL typed value is posted and accepted (202) and is the value the other page shows.
- session-scope ranking through the real client: within 1 s of the admin's write, bob's REAL keystrokes into the composer do not reach his page, his page carries data-cowork-blocked="ranked", and no field intent from bob is accepted (202) by the server while the block holds.
- inline objects rebuilt every render: across the whole mirrored scenario neither page restarts its session (no presence-channel unsubscribe, no member_removed for a peer that stayed), and the checks above hold with the objects rebuilt.
- an early-joined channel: the later peer joins its presence channel at least 1 s before its transport attaches, and its page still lists the peer that was there first.
- late join seen without a reload: when bob joins about 1 s after the admin, BOTH pages show both people (the indicator reads 2 people) within 10 s, with no reload.
- starter leaves, then the session expires: with presence idle_ms configured to 6000 and end_when_starter_leaves true, and the client heartbeat at 2000 ms, closing the starter's browser ends the session: within idleMs plus 20 s the server's re-sync answers state ended (reason starter-left) and the remaining page no longer lists the starter.
- the run records the commit of each co-work package it loaded: fancy-cowork-py from the functions its requests ran, in both host processes (the unbound one and the bound one), each source file checked against the installed package; agent-integrations and fancy-query from the browser's coverage. A run that cannot prove which Python code ran fails and credits nothing.
TXT;

return [
    [
        'slug' => 'cowork-python-v1',
        'backend' => 'python',
        'title' => 'Co-work: two people share one live UI over Python and Genie WebSockets',
        'brief' => 'A Python app (the standard library\'s HTTP server with fancy-cowork, publishing over Genie\'s WebSockets service with the package\'s own publisher) lets two people share live UI through @particle-academy/agent-integrations, with @particle-academy/fancy-query as the socket. Drive two headless browser peers through the same scenarios as the Laravel and Node legs: nothing works until the host binds its contracts; consent none, notify and accept behave as configured; under ranked control the lower-ranked person\'s real keyboard and clicks are blocked while the higher rank is active and handed back at idleMs; follow, drive and independent views behave as configured; masked field values never leave the browser; the server refuses off-origin, oversize, rate-exceeding and host-refused intents with their reasons; and Mirrored set-up (mutual follow on one route, a shared composer under server routing, session-scope ranking, inline objects rebuilt every render, an early-joined channel, a late join, and a starter who leaves) behaves as the contract says.',
        'structural' => $structural,
        'semantic' => 'Two scripted browser peers: no semantic verdict applies. The structural checks are the whole judgement.',
    ],
];
