<?php

declare(strict_types=1);

namespace App\Lab\Tests;

use App\Lab\Docs\DocTools;

/**
 * One test, as written: what a lab is asked to run, and both expectations.
 *
 * ## One shape for both labs, and for every test
 *
 * A documents test names a `kind` (workbook, deck, document). A flow test names
 * the node kinds its graph must use, whether it is expected to pause for a
 * person, and the `input` its run starts with. Everything else is the same
 * instrument: a brief, a structural expectation and a semantic one, written
 * BEFORE anything runs. The tests flabs ships with are this shape too.
 *
 * ## Lanes are not part of it
 *
 * They were, frozen into the digest, so a test could only ever run the matrix it
 * was approved with, all at once. A lane says HOW a test is run -- which runtime,
 * which model builds -- not what the test asks, so it lives in `lab_test_lanes`
 * where a person adds, changes and runs lanes freely. Approval covers the words.
 *
 * ## The digest is what freezes it
 *
 * The canonical form is sorted and hashed. An approved test cannot change, so
 * a run can always name the exact words it was judged against, and a change
 * becomes a new revision with a new digest rather than an edit under an old one.
 */
final readonly class TestSpec
{
    public const LAB_DOCUMENTS = 'documents';

    public const LAB_FLOW = 'flow';

    /**
     * Web pages built with fancy-cms by the website-builder agent
     * (.ai/plans/website-builder-agent.md). Two kinds: `page`, one landing page
     * judged on its PHP render; and `site`, a whole kit site served by the
     * golden host and judged in a real browser
     * (.ai/plans/lab-full-kit-site-benchmark.md, App\Lab\KitSite).
     */
    public const LAB_SITES = 'sites';

    /**
     * `copilot`: an MCP client drives a kit site through agent-integrations
     * bridges (the `human-plus-copilot` benchmark, App\Lab\KitSite\KitCopilotRunner).
     * `sidecar`: a Laravel app built from the starter kit calls a real sidecar
     * process with service tokens (the `sidecar-auth` benchmark,
     * App\Lab\Sidecar\SidecarRunner).
     * `passkeys`: a browser with a virtual WebAuthn authenticator drives a
     * Laravel or Node passkey backend (the `passkeys` benchmark,
     * App\Lab\Passkeys\PasskeysRunner).
     * `cowork`: two headless browser peers share one live UI over a Laravel
     * host with fancy-cowork and Reverb (the `cowork` benchmark,
     * App\Lab\Cowork\CoworkRunner).
     * `agent-chat`: a headless browser shares one chat surface with a scripted
     * Prism Harness agent over a Laravel host with fancy-chat-php (the
     * `agent-chat` benchmark,
     * App\Lab\AgentChat\AgentChatRunner).
     * `cli`: the candidate fancy-cli vendors components and a flow node into a
     * scratch Vite + React project from a loopback registry, and the project
     * builds (the `cli` benchmark, App\Lab\Cli\CliRunner).
     * `fun-lab`: a scripted gamification season played through the candidate
     * laravel-fun-lab in the starter kit (the `fun-lab` benchmark,
     * App\Lab\FunLab\FunLabRunner).
     * `sign`: a real e-signature envelope sent, signed by email code and
     * verified, through the candidate fancy-sign in the starter kit and
     * fancy-sign-ui in a headless browser (the `sign` benchmark,
     * App\Lab\Sign\SignRunner).
     * `pixel`: the Fancy badge and beacon embedded on a host page through the
     * candidate fancy-pixel in a headless browser, and verified by the
     * candidate fancy-heuristics' detector (the `pixel` benchmark,
     * App\Lab\Pixel\PixelRunner).
     *
     * `graph`: every built-in fancy-graph view, 2D and 3D, mounted in a
     * headless browser through the candidate's public API (the `graph`
     * benchmark, App\Lab\Graph\GraphRunner).
     * `http-guard`: request guards and the one error envelope over a real
     * Laravel host (the candidate fancy-http-guard) and a real FastAPI host
     * (the candidate fancy-http-guard-py), normalised in Node by the candidate
     * fancy-http-errors (the `http-guard` benchmark,
     * App\Lab\HttpGuard\HttpGuardRunner).
     * `git-adapter`: one provider's fancy-git adapter twins (TypeScript and
     * PHP) driven through the same scenarios against the lab's own fake
     * provider server (the `git-adapter` benchmark,
     * App\Lab\GitAdapter\GitAdapterRunner).
     * `laravel-jobs`: the candidate laravel-jobs in a real Laravel host (the
     * starter kit and the host half a consumer writes), with the candidate
     * job-board's JobsClient driven at it over HTTP (the `laravel-jobs`
     * benchmark, App\Lab\LaravelJobs\LaravelJobsRunner).
     * `laravel-host`: ONE PHP package's candidate (fancy-seo, laravel-courses,
     * fancy-mlm-php or fancy-live, named by the lane's reference) in a real
     * Laravel host with the half a consumer writes, driven over HTTP and
     * in-process (the `laravel-host` benchmarks, App\Lab\LaravelHost\LaravelHostRunner).
     * `connector-forward`: fancy-connector-core's forward parser called by an
     * Inbox host in PHP and in Node over the same inbound mail (the
     * `connector-forward` benchmark, App\Lab\ConnectorForward\ConnectorForwardRunner).
     * `map`: a consumer page using fancy-map with Leaflet, every tile drawn on
     * loopback (App\Lab\Map\MapRunner).
     *
     * `language-twins`: one family of packages that promise the same behaviour
     * in PHP, Node and Python, each doing the same job through its public API
     * against hand-written expectations (App\Lab\LanguageTwins\TwinRunner).
     *
     * @var list<string>
     */
    public const SITE_KINDS = ['react-native', 'audio-consumer', 'tui-consumer', 'catalog-node', 'catalog-laravel', 'features-python', 'pdf-reader-python', 'chat-python', 'catalog-python', 'trading-core', 'flow-mcp-node', 'pwa-lifecycle', 'screens-template', 'devtools-panel', 'code-editor', 'heuristics-collector', 'page', 'site', 'copilot', 'sidecar', 'passkeys', 'cowork', 'agent-chat', 'cli', 'fun-lab', 'sign', 'template', 'pixel', 'graph', 'map', 'screens', 'http-guard', 'git-adapter', 'laravel-jobs', 'laravel-host', 'connector-forward', 'advisor', 'inertia-server', 'language-twins', 'chart-mail', 'hash-chain', 'agent-flo', 'terminal-host', 'terminal-pty'];

    /**
     * @param  list<string>  $mustUseKinds
     * @param  list<int>  $referenceIds
     * @param  array<string,mixed>  $input  the payload a flow run starts with
     */
    public function __construct(
        public string $lab,
        public string $title,
        public string $brief,
        public string $structural,
        public string $semantic,
        public ?string $kind = null,
        public array $mustUseKinds = [],
        public bool $expectsPause = false,
        public array $referenceIds = [],
        public array $input = [],
    ) {}

    /** @return array<string,mixed> */
    public function canonical(): array
    {
        $ids = array_map('intval', $this->referenceIds);
        sort($ids);

        $kinds = array_map('strval', $this->mustUseKinds);
        sort($kinds);

        $spec = [
            'brief' => $this->brief,
            'expects_pause' => $this->expectsPause,
            'kind' => $this->kind,
            'lab' => $this->lab,
            'must_use_kinds' => $kinds,
            'reference_ids' => $ids,
            'semantic' => $this->semantic,
            'structural' => $this->structural,
            'title' => $this->title,
        ];

        // The input is part of what is approved: the same brief started with a
        // different payload is a different test. Left out when empty, so every
        // test approved before inputs existed still matches its digest.
        if ($this->input !== []) {
            $spec['input'] = $this->input;
        }

        ksort($spec);

        return $spec;
    }

    public function digest(): string
    {
        return hash('sha256', json_encode($this->canonical(), JSON_THROW_ON_ERROR));
    }

    /**
     * Why this spec cannot be stored, or an empty list.
     *
     * Checked at DRAFT time, never at run time. A test that names a kind the
     * registry does not have would otherwise fail its run as "the agent did not
     * use the required kind", which reads as an agent failure and is not one.
     *
     * @param  list<string>  $flowKinds  the registry's bare kind names
     * @return list<string>
     */
    public function errors(array $flowKinds = []): array
    {
        $errors = [];

        foreach (['title', 'brief', 'structural', 'semantic'] as $field) {
            if (trim($this->{$field}) === '') {
                $errors[] = "{$field} is empty. Both expectations must be written before anything runs.";
            }
        }

        if ($this->lab === self::LAB_DOCUMENTS) {
            if (! in_array($this->kind, DocTools::KINDS, true)) {
                $errors[] = 'kind must be one of '.implode(', ', DocTools::KINDS).'.';
            }

            if ($this->input !== []) {
                $errors[] = 'input is for flow tests; a documents run starts from its brief.';
            }
        } elseif ($this->lab === self::LAB_SITES) {
            if (! in_array($this->kind, self::SITE_KINDS, true)) {
                $errors[] = 'kind must be one of '.implode(', ', self::SITE_KINDS).'.';
            }

            if ($this->input !== []) {
                $errors[] = 'input is for flow tests; a sites run starts from its brief.';
            }
        } elseif ($this->lab === self::LAB_FLOW) {
            $unknown = array_values(array_diff($this->mustUseKinds, $flowKinds));

            if ($unknown !== []) {
                $errors[] = 'must_use_kinds names kinds the registry does not have: '.implode(', ', $unknown).'.';
            }
        } else {
            $errors[] = 'lab must be documents, flow or sites.';
        }

        return $errors;
    }
}
