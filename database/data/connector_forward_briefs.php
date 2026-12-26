<?php

declare(strict_types=1);

/*
| The `connector-forward` benchmark (App\Lab\ConnectorForward):
| fancy-connector-core's forward parser (TypeScript parseForward, PHP
| Forward::parse, release 0.16.0), used the way its owner described: an Inbox
| host receives inbound mail and records who it is from. Both twins run the
| same scenarios through a host written in each language. The scenarios are
| lanes/connector-forward/scenarios.json; the structural text is what
| App\Lab\ConnectorForward\ConnectorForwardChecks checks, step by step; keep
| the two in step.
|
| The words are what is approved, and they are written before anything runs.
*/

return [
    [
        'slug' => 'connector-core-forward-v1',
        'title' => 'fancy-connector-core forward parser: an Inbox host records the client, not the forwarder, in TypeScript and PHP',
        'brief' => "An Inbox host receives inbound mail the way a provider's inbound webhook delivers it: the verified envelope sender, the outer subject and date, and the message (raw MIME, or the text and html parts a provider read returns). A user forwards a client's message by hand from one of their OWN aliases, from Gmail, Outlook, Apple Mail, or as an attached .eml. The host calls fancy-connector-core's forward parser (Forward::parse in a consumer's PHP project, parseForward in a consumer's Node project) and records the CLIENT as the sender: name, address, date and subject. A message that is not a forward is recorded from its envelope as it arrived, with nothing invented. A forward from someone who is NOT one of the host's users is text anyone could have typed, so the host keeps that sender and does not re-attribute it. Hostile messages (200,000-character dash, angle-bracket and whitespace runs, 50,000 separators, 100,000 unclosed tags, an entity flood) must each be answered quickly. Check every record, that `none` invents nothing, that trust holds, that the TypeScript and PHP hosts agree on every parse and record, that nothing hostile takes longer than the bound, and that both twins ran the same release.",
        'structural' => <<<'TXT'
The candidate's PHP package (loaded through a consumer's Composer autoloader) and its npm package (built and packed from the same commit, installed into a consumer's Node project) are each called by an Inbox host written in that language, the half a consumer writes from the package's guide: it receives each scenario's inbound message with its verified envelope sender, parses it, applies the host's trust policy (the envelope address is one of the host's own users' aliases, compared exactly, ignoring case), stores the record in its own SQLite file and reads it back. Both hosts run every scenario. The corpus messages are byte copies of the package's own authored corpus. No model is called and nothing leaves the machine.
- attribution: every hand-forward from a known user's alias (Gmail text and html-only, Outlook with an underscore rule and with -----Original Message----- and [mailto:], a name-only Outlook From, Apple Mail, an attached .eml, a nested forward, a wrapped To, the text and html parts a provider returns, and CRLF text) is parsed as the client's format and stored with the CLIENT as the sender: exactly the name, address, date (raw, local and iso) and subject the scenario names, marked attributed.
- none-passthrough: every message that is not a forward (From lines with no separator, a separator with no From, a client writing directly from a bare address, German labels, empty parts) parses as `none` with every other field null, and is stored with the envelope sender, subject and date exactly as they arrived: a missing name stays null and nothing is inferred from a domain.
- trust: every forward from a sender who is NOT a known user (a stranger, a lookalike domain, a display name that is a user's address, a client forwarding a block that names the owner) is detected as a forward, and is stored with the envelope sender, never re-attributed.
- parity: for every scenario the TypeScript and PHP hosts store the same record and acted on the same parse, compared by the sha256 of each value's canonical JSON.
- hostile-time-bounds: every hostile input is answered, and stored, inside 1,500 ms on each twin.
- versions: each twin records the release it loaded, and both name the same release.
TXT,
        'semantic' => 'Scripted inbound mail through two scripted hosts: no semantic verdict applies. The structural checks are the whole judgement.',
    ],
];
