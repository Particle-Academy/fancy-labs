<?php

declare(strict_types=1);

namespace App\Lab\Heuristics;

final class HeuristicsBrief
{
    public static function get(): array
    {
        return [
            'slug' => 'heuristics-python-v1',
            'title' => 'Python heuristics: credentialed browser collection and stored analytics',
            'brief' => 'Run the selected fancy-heuristics-py candidate with ASGIApp and SQLiteStore through a small standard-library HTTP test bridge, not a production ASGI server. A real browser on another loopback origin uses the released fancy-heuristics-js 0.4.0 and fancy-pixel 0.6.0. Headers and OPTIONS pass through ASGIApp unchanged. No model or paid service is called. Only measured request execution at the installed candidate commit earns coverage.',
            'structural' => <<<'TEXT'
- instrument: released fixture versions, clean browser/host evidence, complete owned-process teardown.
- cors: real cross-origin preflight and POST retain reflected Origin, credentials and Vary; the browser sends its cookie.
- v2: the collector stores four distinct v2 events with the expected taxonomy and pathname.
- session: those events produce one four-event, one-view session with the correct landing, exit and two-second duration.
- replay: replaying the real serialized batch returns its receipt without changing events or session totals.
- heatmap: three real pointer/click samples produce two cells with counts 2/1 and weights 1/0.5.
- pixel-privacy: the mounted released pixel sends liveness, and its public beacon API sends a query/fragment-bearing path that is stored as pathname only.
- ip-privacy: persisted pixel hashes are keyed; neither raw loopback IP appears in the SQLite database or its sidecars.
- denied-origin: another origin receives no CORS grant on preflight and the browser never sends its POST.
TEXT,
            'semantic' => '',
        ];
    }
}
