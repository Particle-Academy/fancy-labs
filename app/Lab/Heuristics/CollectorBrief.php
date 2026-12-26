<?php

declare(strict_types=1);

namespace App\Lab\Heuristics;

final class CollectorBrief
{
    public static function get(): array
    {
        return ['slug' => CollectorRunner::REFERENCE, 'title' => 'Heuristics collector: consent, navigation and address privacy',
            'brief' => 'Install the exact fancy-heuristics-js candidate tarball as a consumer. One headless browser exercises its npm module and built script-tag file against the installed PHP heuristics server on another loopback origin, with private SQLite. Judge raw request bodies and the database rows. Server redaction cannot hide a browser leak. No model, paid provider, shared database or canonical install is used. Credit only measured execution of both exact candidate bundles; the PHP fixture earns no credit.',
            'structural' => <<<'TEXT'
- instrument: one owned browser, two loopback origins, installed PHP server, complete teardown, exact candidate version and measured bundle bytes; script-tag build contains no import.
- consent: denied sends nothing; granted stores ui.view, ui.activate and engage events under one session.
- navigation: one view for each real address, including two addresses differing only by token; duplicate signals do not create extra views.
- privacy: made-up secrets in path, host route pattern and a real next-page referrer are absent from every request body and stored row.
- exclusions: excluded pages send nothing, including after navigation; the next allowed page sends only the previous origin as referrer.
- policy: a throwing redactor sends nothing, while redactPaths:false is a positive control that sends the raw made-up value.
TEXT."\n".CollectorConformance::REQUIREMENT,
            'semantic' => 'Deterministic shared browser expectations and raw-body controls decide; no model reviewer applies.'];
    }
}
