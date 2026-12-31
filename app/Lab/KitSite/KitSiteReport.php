<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use App\Lab\Tests\LabTest;
use App\Lab\Verdict;

/** What a kit site lane settles with. The reference lane is a control: its structural verdict decides. */
final readonly class KitSiteReport
{
    /** @param array<string,mixed> $detail @param array<string,mixed> $stack */
    public function __construct(
        public LabTest $test,
        public Verdict $structural,
        public array $detail,
        public array $stack,
        public string $kind = 'kit-site',
    ) {}

    public function isClean(): bool
    {
        return $this->structural->passed();
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $shape = static fn (Verdict $v): array => ['outcome' => $v->outcome->value, 'reasoning' => $v->reasoning, 'evidence' => $v->evidence];

        return [
            'test' => $this->test->id,
            'title' => $this->test->title,
            'kind' => $this->kind,
            'structural' => $shape($this->structural),
            'semantic' => $shape(Verdict::unknown(match ($this->kind) {
                'chart-mail' => 'A real SQLite mail queue and local transport; independent PNG and MIME checks decide. No browser or model is called.',
                'hash-chain' => 'Separate PHP processes write and verify a real database stream: deterministic checks decide; no model is called.',
                'terminal-host', 'terminal-pty' => 'A scripted real Node terminal consumer: structural checks decide; no model or paid semantic reviewer is used.',
                'advisor' => 'Scripted HTTP checks of a real model-backed advisor; no paid semantic judge is used. Model costs are recorded explicitly.',
                'inertia-server' => 'Real HTTP and browser checks of the Inertia server protocol; no model or paid semantic judge is used.',
                'kit-copilot' => 'A scripted MCP client: no semantic verdict applies. A model copilot lane is a later phase.',
                'sidecar-auth' => 'A scripted sidecar caller: no semantic verdict applies. The structural checks are the whole judgement.',
                'passkeys' => 'A scripted browser with a virtual authenticator: no semantic verdict applies. The structural checks are the whole judgement.',
                'agent-chat' => 'A scripted browser and a scripted agent: no semantic verdict applies. The structural checks are the whole judgement.',
                'fun-lab' => 'A scripted gamification season: no semantic verdict applies. The structural checks are the whole judgement.',
                'sign' => 'A scripted signing ceremony in a headless browser: no semantic verdict applies. The structural checks are the whole judgement.',
                'pixel' => 'A scripted embed in a headless browser: no semantic verdict applies. The structural checks are the whole judgement.',
                'trading-core' => 'A plain Node public-API consumer with deterministic decimal, order and position checks; no model is called.',
                'flow-mcp-node' => 'A separate Node MCP server and an external stdio client: deterministic protocol and workflow checks; no model is called.',
                'catalog-python' => 'The installed Python catalog and a loopback HTTP Stripe stand-in; deterministic checks decide, with no model calls.',
                'features-python' => 'The installed Python features and a loopback HTTP consumer app; deterministic checks decide, with no model calls.',
                'pdf-reader-python' => 'The installed Python PDF reader processes runtime PHP-authored uploads; independent text, geometry, refusal and source checks decide, with no model calls.',
                'chat-python' => 'The installed Python chat and a loopback HTTP consumer app; deterministic checks decide, with no model calls.',
                'catalog-node', 'catalog-laravel' => 'The installed Node or Laravel catalog and a loopback HTTP Stripe stand-in; deterministic checks decide, with no model calls.',
                'tui-consumer' => 'The installed Fancy TUI in a real owned pseudo-terminal with its external MCP bridge; deterministic checks, no model calls.',
                'audio-consumer' => 'The installed Fancy Audio in a generated-signal browser host; deterministic checks, no model calls.',
                'pwa-lifecycle' => 'Production builds, real service workers and one finite headless browser; no model is called.',
                'screens-template' => 'Both template runtimes and one real kit browser; deterministic checks decide and no model is called.',
                'code-editor' => 'Real keyboard and caret observations in Chromium and WebKit; timings are recorded without a performance verdict. No model is called.',
                'devtools-panel' => 'One real browser and the packed diagnostics consumer in both host themes; no model is called.',
                'react-native' => 'A packed Expo consumer, native component tests and exact-commit Android/iOS device jobs; no model is called. Real phones, TalkBack and VoiceOver are not tested.',
                'heuristics-collector' => 'One real browser, the installed PHP collector and private SQLite: raw request and stored-row controls decide. No model is called.',
                'heuristics-python' => 'A real browser and Python ASGI app through a small test bridge: the stored-state and transport checks are the whole judgement. No model is called.',
                'graph' => 'A scripted browser session over a package\'s public API: no semantic verdict applies. The structural checks are the whole judgement.',
                'map' => 'A scripted page in a headless browser: no semantic verdict applies. The structural checks are the whole judgement.',
                'screens' => 'A scripted React consumer and server render: no semantic verdict applies. The structural checks are the whole judgement.',
                'http-guard' => 'Scripted requests to two real hosts and a scripted normaliser: no semantic verdict applies. The structural checks are the whole judgement.',
                'language-twins' => 'Scripted drivers over committed cases: no semantic verdict applies. The structural checks are the whole judgement.',
                'git-adapter' => 'Scripted scenarios against a scripted server: no semantic verdict applies. The structural checks are the whole judgement.',
                'connector-forward' => 'Scripted inbound mail through two scripted hosts: no semantic verdict applies. The structural checks are the whole judgement.',
                'agent-flo' => 'A real local consumer with scripted provider replies: the native checks are the whole judgement.',
                'laravel-jobs' => 'A scripted host and a scripted client: no semantic verdict applies. The structural checks are the whole judgement.',
                'laravel-host' => 'A scripted host and a scripted client: no semantic verdict applies. The structural checks are the whole judgement.',
                default => 'A hand-written reference site: no semantic verdict applies. The model rubric is Phase 3.',
            })),
            ...$this->detail,
            'clean' => $this->isClean(),
            'filed_at' => now()->toAtomString(),
        ];
    }
}
