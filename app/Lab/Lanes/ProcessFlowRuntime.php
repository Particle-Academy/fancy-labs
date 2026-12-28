<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use App\Lab\Hermetic;
use App\Lab\KitSite\KitProcessEnv;
use RuntimeException;

/**
 * A Flow engine in another language: Node, Python or Rust, driven through a
 * lane runner under `lanes/<runtime>/` with one JSON contract.
 *
 *     <runner> version              → {"name", "version"}
 *     <runner> kinds                → every kind id the engine has an executor for
 *     <runner> run <request.json>   → {"ok", "errors", "warnings", "paused", "paused_detail", "outputs", "unsupported", "snapshots", "snapshots_omitted"}
 *
 * `snapshots` is every `lab_snapshot` record the run emitted, as
 * `{node, label, value}` in run order, collected up to the request's
 * `snapshotLimits.maxCount` with the rest counted in `snapshots_omitted`. The
 * size bound is applied HERE, by {@see SnapshotEvidence}, so a truncated value
 * is the same bytes whichever engine produced it.
 *
 * The request carries the exported schema, the payload per entry node (computed
 * here, once, so every engine is seeded identically) and the stored workflows a
 * `subflow` may resolve. Each runner registers the lab's five kinds, ported
 * beside it, and the same hermetic capabilities the PHP lab binds.
 *
 * A runner that crashes is an exception. A runner that answers without the
 * fields a verdict reads from is one too: a missing `warnings` read as "no
 * warnings" would pass a graph whose edges deliver nothing.
 * Rust additionally reports `engine_identity` on every run; it must match
 * Cargo.lock and is retained in the saved report, independently of `version`.
 */
final class ProcessFlowRuntime implements FlowRuntime
{
    private const FIELDS = ['ok', 'errors', 'warnings', 'paused', 'paused_detail', 'outputs', 'unsupported', 'snapshots', 'snapshots_omitted'];

    private ?LaneNpmRuntime $nodeBinding = null;

    /** @param list<string> $command */
    private function __construct(
        private readonly string $runtime,
        private readonly array $command,
        private readonly ?string $npmBase = null,
        private readonly ?array $rustSelection = null,
    ) {}

    public static function node(): self
    {
        return new self('node', [(string) config('lab.lanes.node'), base_path('lanes/node/flow-runner.mjs')]);
    }

    public static function python(): self
    {
        return new self('python', [ProcessDocRuntime::venvPython((string) config('lab.lanes.python_venv')), '-B', base_path('lanes/python/flow_runner.py')]);
    }

    /** A control's verified private runtime; never change shared selection. */
    public static function nodeIn(string $base): self
    {
        return new self('node', [(string) config('lab.lanes.node'), base_path('lanes/node/flow-runner.mjs')], $base);
    }

    public static function rust(): self
    {
        $selected = RustJsonHost::selected();

        return new self('rust', [self::rustBinary()], null, $selected);
    }

    /** Where `cargo build --release` leaves the Rust lane runner. */
    public static function rustBinary(): string
    {
        $selected = RustJsonHost::selected();
        if ($selected !== null) {
            return RustJsonHost::existing($selected)['binary'];
        }
        $dir = (string) config('lab.lanes.rust_target');
        $name = PHP_OS_FAMILY === 'Windows' ? 'flabs-flow-lane.exe' : 'flabs-flow-lane';

        return $dir.DIRECTORY_SEPARATOR.'release'.DIRECTORY_SEPARATOR.$name;
    }

    public function name(): string
    {
        return $this->runtime;
    }

    public function package(): array
    {
        if ($this->npmBase !== null) {
            throw new RuntimeException('A private Flow UX runtime requires its own measured package evidence, not a version probe.');
        }
        if ($this->runtime === 'node') {
            return ($this->nodeBinding ??= new LaneNpmRuntime('fancy-flow'))->package(base_path('lanes/node/flow-runner.mjs'), ['version'], 'The node flow lane could not report its engine');
        }
        $package = LaneProcess::json("The {$this->runtime} flow lane could not report its engine", [...$this->command, 'version'],
            $this->rustSelection === null ? null : KitProcessEnv::make(':memory:'));

        return ['name' => (string) ($package['name'] ?? ''), 'version' => isset($package['version']) ? (string) $package['version'] : null,
            'reference' => ProcessDocRuntime::commitOf($package)];
    }

    public function executableKinds(): ?array
    {
        return array_values(array_map('strval', $this->call('list its kinds', ['kinds'])));
    }

    public function run(array $schema, array $initialInputs): array
    {
        $request = [
            'schema' => $schema,
            // An empty PHP array encodes as `[]`; every engine reads the seeds
            // as a map of node id to payload, so it goes as an object.
            'initialInputs' => (object) array_map(static fn (array $payload): object => (object) $payload, $initialInputs),
            'workflows' => [Hermetic::SUBFLOW_NAME => Hermetic::subflowTarget()],
            'snapshotLimits' => ['maxCount' => SnapshotEvidence::limits()['max_count']],
        ];

        $answer = LaneProcess::withDocument(
            $request,
            fn (string $file): array => $this->call('run the graph', ['run', $file]),
        );

        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $answer)) {
                if ($this->runtime === 'node' && is_array($answer['engine_evidence'] ?? null)) {
                    throw new FlowMeasurementFault("The node flow lane answered without `{$field}`.", $answer['engine_evidence']);
                }
                throw new RuntimeException("The {$this->runtime} flow lane answered without `{$field}`.");
            }
        }

        $identity = null;
        if ($this->runtime === 'rust') {
            $identity = $answer['engine_identity'] ?? null;
            foreach (self::lockedRustIdentity() as $field => $expected) {
                if (! is_array($identity) || ($identity[$field] ?? null) !== $expected) {
                    throw new RuntimeException("Rust run identity does not match Cargo.lock ({$field}). Rebuild the Rust lane from its locked source.");
                }
            }
            if ($this->rustSelection !== null) {
                RustJsonHost::existing($this->rustSelection);
                RustJsonHost::verifyIdentity($this->rustSelection, (array) ($identity['json'] ?? []));
            }
        }

        $result = [
            'ok' => (bool) $answer['ok'],
            'errors' => array_values(array_map('strval', (array) $answer['errors'])),
            'warnings' => array_values(array_map('strval', (array) $answer['warnings'])),
            'paused' => (bool) $answer['paused'],
            'paused_detail' => $answer['paused_detail'],
            'outputs' => (array) $answer['outputs'],
            'unsupported' => array_values(array_map('strval', (array) $answer['unsupported'])),
            ...SnapshotEvidence::bound(array_values((array) $answer['snapshots']), (int) $answer['snapshots_omitted']),
            ...(isset($answer['engine_evidence']) ? ['engine_evidence' => $answer['engine_evidence']] : []),
            ...($identity !== null ? ['engine_identity' => $identity] : []),
        ];
        if (! isset($answer['engine_evidence']) && $this->runtime === 'node' && $this->npmBase === null && ($schema['graph']['nodes'] ?? []) !== []
            && $result['unsupported'] === [] && $result['errors'] === [] && ($result['ok'] || $result['paused'])) {
            $this->nodeBinding?->completed('run');
        }

        return $result;
    }

    /** Identity must come from this run; a separate version probe proves no execution. */
    private static function lockedRustIdentity(): array
    {
        $lock = file_get_contents(base_path('lanes/rust/Cargo.lock'));
        if ($lock === false) {
            throw new RuntimeException('Rust run identity cannot be checked without Cargo.lock.');
        }
        $identities = [];
        foreach (explode('[[package]]', str_replace("\r\n", "\n", $lock)) as $package) {
            if (! preg_match('/^name\s*=\s*"fancy-flow"\s*$/m', $package)) {
                continue;
            }
            if (! preg_match('/^version\s*=\s*"([^"]+)"\s*$/m', $package, $version)
                || ! preg_match('/^source\s*=\s*"git\+[^"\n]+#([0-9a-f]{40})"\s*$/m', $package, $commit)) {
                throw new RuntimeException('Rust run identity requires a version and pinned git commit in Cargo.lock.');
            }
            $identities[] = ['runtime' => 'rust', 'name' => 'fancy-flow', 'version' => $version[1], 'commit' => $commit[1]];
        }
        if (count($identities) !== 1) {
            throw new RuntimeException('Rust run identity requires exactly one fancy-flow package in Cargo.lock.');
        }

        return $identities[0];
    }

    private function call(string $what, array $args): array
    {
        if ($this->npmBase !== null) {
            return LaneProcess::json('The private node flow lane could not '.$what,
                [(string) config('lab.lanes.node'), base_path('lanes/node/fixture-entry.mjs'), $this->npmBase,
                    base_path('lanes/node/flow-runner.mjs'), ...$args, '--flabs-npm-base='.$this->npmBase, '--flabs-strict-npm'],
                KitProcessEnv::make(':memory:'));
        }

        if ($this->runtime === 'node') {
            $binding = $this->nodeBinding ??= new LaneNpmRuntime('fancy-flow');

            return ($args[0] ?? null) === 'run'
                ? $binding->runFlow(base_path('lanes/node/flow-runner.mjs'), $args, 'The node flow lane could not '.$what)
                : $binding->call(base_path('lanes/node/flow-runner.mjs'), $args, 'The node flow lane could not '.$what);
        }

        return LaneProcess::json("The {$this->runtime} flow lane could not {$what}", [...$this->command, ...$args],
            $this->rustSelection === null ? null : KitProcessEnv::make(':memory:'));
    }
}
