<?php

declare(strict_types=1);

/*
| The `sign` benchmark (App\Lab\Sign): a real e-signature envelope through the
| candidate fancy-sign (with fine-print) in the starter kit and the candidate
| fancy-sign-ui in a headless browser. The structural text is what
| App\Lab\Sign\SignChecks checks, step by step; keep the two in step.
*/

$structural = <<<'TXT'
A quote is sent, read and signed in a real browser, through the candidate particle-academy/fancy-sign (with the candidate fine-print it renders with) installed into the starter kit as a consumer installs it, and the candidate @particle-academy/fancy-sign-ui built into the browser app. Every step is judged from what the host answered, what its hash chain recorded and what the browser showed.
- The org admin turns per-page initials on (OrgSigningSettings); the save answers 200.
- The sender's per-page select is locked to the organisation's setting; Send is staged for confirmation; the envelope is created (201) and sent (200) under the default web + auth middleware, CSRF included, and carries the organisation's per-page initials and an as-sent hash.
- Per-page initials sit on every authored page 1 to N and never on the generated final page N+1, which carries the signer's signature and date fields; the quote's own signature and date fields are present.
- The signer, with no account and none of the sender's session, opens the mailed link and gets a view code by email. A wrong code shows otp_invalid and answers 422 otp_invalid, while the chain's otp.failed keeps otp_wrong; the right code still opens the ceremony.
- Consent comes before the server-observed document.opened (both with the signer's IP), and the host is handed the as-sent PDF bytes.
- Every page is reported viewed, as page.viewed events with source client, each labelled "reported by the signer's browser" on the timeline.
- The view code sent as the accept code is refused (otp_invalid, 422) and signs nothing; one accept otp.failed is recorded.
- A fresh accept code signs (200); signer.signed names the accept otp.verified as its evidence; the envelope completes with an fsig_v1_ token and a seal; the certificate of completion is shown and served as a PDF; every required field was completed.
- The chain holds every event type of the ceremony, seq 1 to n, and the timeline shows all of them.
- Independently, with node:crypto only: the chain, its head, the token, the key id, the Ed25519 seal against the host's published key, the final hash and the as-sent prefix verify; a PDF with a byte appended, events with one IP changed, and a record with a signer renamed are each caught.
- The package's verifier passes the genuine set and names final_hash_mismatch and chain_broken for the two tamperings.
- No one-time code and no link token appears in the record; every refusal carries an x-request-id; no request answers 5xx.
- The run records the fancy-sign, fine-print and fancy-sign-ui commits it loaded.
TXT;

$semantic = 'A scripted signing ceremony: no semantic verdict applies. The structural checks are the whole judgement.';

return [
    [
        'slug' => 'sign-quote-v1',
        'title' => 'fancy-sign: send a quote, have a customer with no account sign it by email code, and verify the sealed result',
        'brief' => 'A consumer adds e-signature to their Laravel app with fancy-sign and fancy-sign-ui (simple electronic signatures). The org admin turns per-page initials on. A sender sends a two-page quote to a customer. The customer, who has no account, opens the emailed link, enters an emailed code (after one wrong try), consents, reads every page, types a signature, completes the fields, and signs with a fresh code (after trying the first code again). Check the per-page initials never land on the final signature page, every view and sign event is in one hash chain with the browser-reported ones labelled, the sealed result verifies on its own and through the package\'s verifier, and tampering with the PDF or the events is named.',
        'structural' => $structural,
        'semantic' => $semantic,
        // 2026-11-18: fancy-sign 0.3.0's request changes (migration 2026_11_18_000300_amend_sign_request_changes).
        'amendment_request_changes' => [
            'reason' => 'fancy-sign 0.3.0 and fancy-sign-ui 0.2.0 add Request changes (owner-approved q_8c180eab): beside Decline, the signer sends a required message, chained as signer.requested_changes, and the envelope stays open. The ceremony now asks for changes once before signing, and a check holds it to the chain, the timeline and the completion.',
            'brief' => 'A consumer adds e-signature to their Laravel app with fancy-sign and fancy-sign-ui (simple electronic signatures), and closes deals from the package\'s host hook. The org admin turns per-page initials on. A sender sends a two-page quote to a customer. The customer, who has no account, opens the emailed link, enters an emailed code (after one wrong try), consents, reads every page, asks the sender for a change, then types a signature, completes the fields, and signs with a fresh code (after trying the first code again). Check the per-page initials never land on the final signature page, the request for changes is chained with its text and does not end the envelope, every view and sign event is in one hash chain with the browser-reported ones labelled, the host is told about every chained event exactly once, the sealed result verifies on its own and through the package\'s verifier, and tampering with the PDF or the events is named.',
            'structural' => $structural."\n- The host hook: a SignListener bound in the starter-kit host receives every event of the envelope's chain exactly once, with the chain's seq and type, in seq order, and nothing twice.\n- Request changes: before signing, the signer sends one request for changes; it answers 200, the ceremony stays in review with Sign available, the chain holds exactly one server-observed signer.requested_changes carrying the signer's text, the timeline shows it, and the signer then signs and the envelope completes.",
        ],
        // 2026-11-18: fancy-sign 0.2.0's host hook (migration 2026_11_18_000200_amend_sign_host_hook).
        'amendment' => [
            'reason' => 'fancy-sign 0.2.0 adds the host hook (owner-approved q_c2b20c9e): every event committed to an envelope\'s chain is delivered to the host, as a Laravel event and to a bound SignListener, after the commit, at least once, carrying its seq. The benchmark binds a SignListener in the starter-kit host and holds what it received to the chain.',
            'brief' => 'A consumer adds e-signature to their Laravel app with fancy-sign and fancy-sign-ui (simple electronic signatures), and closes deals from the package\'s host hook. The org admin turns per-page initials on. A sender sends a two-page quote to a customer. The customer, who has no account, opens the emailed link, enters an emailed code (after one wrong try), consents, reads every page, types a signature, completes the fields, and signs with a fresh code (after trying the first code again). Check the per-page initials never land on the final signature page, every view and sign event is in one hash chain with the browser-reported ones labelled, the host is told about every chained event exactly once, the sealed result verifies on its own and through the package\'s verifier, and tampering with the PDF or the events is named.',
            'structural' => $structural."\n- The host hook: a SignListener bound in the starter-kit host receives every event of the envelope's chain exactly once, with the chain's seq and type, in seq order, and nothing twice.",
        ],
    ],
];
