<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use App\Lab\Docs\Stack;
use Composer\InstalledVersions;
use FancyFlow\Engine\FlowRunner;
use FancyFlow\ExecutorRegistry;
use FancyFlow\NodeKindRegistry;
use FancyFlow\Nodes\Data\DataStoreExecutor;
use FancyFlow\Nodes\Data\MemoryStoreExecutor;
use FancyFlow\Nodes\Structural\SubgraphExecutor;
use FancyFlow\Nodes\Support\ArrayStore;
use FancyFlow\Nodes\Support\ExecutorDeps;
use FancyFlow\Nodes\Support\HttpClient;
use FancyFlow\Nodes\Support\LlmClient;
use FancyFlow\Nodes\Support\Notifier;
use FancyFlow\Nodes\Support\ToolInvoker;
use FancyFlow\Nodes\Support\VectorStore;
use FancyFlow\Runtime\RunOptions;
use FancyFlow\Workflow;
use Throwable;

/**
 * fancy-flow-php, in-process: what every Flow run was before lanes existed.
 *
 * The container's registries carry the lab's own kinds and the hermetic
 * capabilities (see LabFlowServiceProvider), so this runs a graph exactly as the
 * lab always has.
 */
final class PhpFlowRuntime implements FlowRuntime
{
    /**
     * How `FlowRunner::run()` reports a human gate.
     *
     * Answering Prism's three questions about this signal, since they asked
     * before building to it: it SURVIVES SERIALISATION (a string carrying JSON),
     * it NAMES THE NODE AND WHAT IT AWAITS (`nodeId`, `awaiting`), and the
     * durable layer resumes by run id from a process that never saw the original
     * run.
     */
    public const PAUSE_PREFIX = 'fancy-flow:pause:';

    public const PACKAGE = 'particle-academy/fancy-flow-php';

    public function name(): string
    {
        return 'php';
    }

    public function package(): array
    {
        return ['name' => self::PACKAGE, 'version' => InstalledVersions::getPrettyVersion(self::PACKAGE), 'reference' => Stack::reference(self::PACKAGE)];
    }

    public function executableKinds(): ?array
    {
        return null;
    }

    public function run(array $schema, array $initialInputs): array
    {
        try {
            $import = Workflow::import($schema, registry: app(NodeKindRegistry::class));

            $result = (new FlowRunner)->run(
                $import->graph,
                $this->executors(),
                options: new RunOptions(initialInputs: $initialInputs),
            );

            $warnings = [];

            foreach ($result->events as $event) {
                if ($event->type === 'log' && $event->level === 'warn') {
                    $warnings[] = (string) $event->message;
                }
            }

            // A PAUSE IS AN `error`, NOT AN EVENT.
            //
            // `FlowRunner::run()` reports a human gate by returning `ok: false`
            // with `error` prefixed `fancy-flow:pause:` and a JSON payload
            // naming the node and what it awaits:
            //
            //   fancy-flow:pause:{"nodeId":"confirm","awaiting":"approval","detail":{…}}
            //
            // The first draft here watched for a `human-input-requested` event
            // and a `paused` status. Neither exists on this path -- that event
            // is emitted by the DURABLE driver -- so a correctly-pausing graph
            // was read as a failed run, and the scenario that exists to test
            // pausing was the one it broke.
            //
            // Checked as a PREFIX with the payload decoded, not with a substring
            // search: a genuine error whose message happened to quote the marker
            // would otherwise be read as a pause.
            $paused = false;
            $pauseDetail = null;

            if ($result->error !== null && str_starts_with($result->error, self::PAUSE_PREFIX)) {
                $paused = true;
                $pauseDetail = json_decode(substr($result->error, strlen(self::PAUSE_PREFIX)), true);
            }

            return [
                'ok' => $result->ok,
                'paused_detail' => $pauseDetail,
                // `RunResult::$error` is a single nullable string, not a list.
                // `?? []` on an undefined property silently yields [] -- so the
                // first draft read no errors at all and would have called a
                // failed run clean.
                // A pause is not an error, however it is transported.
                'errors' => ($result->error === null || $paused) ? [] : [$result->error],
                'warnings' => $warnings,
                'paused' => $paused,
                'outputs' => $result->outputs,
                'unsupported' => [],
                // What `lab_snapshot` recorded rides the events, not `outputs`.
                ...SnapshotEvidence::fromEvents($result->events),
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'errors' => [$e::class.': '.$e->getMessage()],
                'warnings' => [],
                'paused' => false,
                'paused_detail' => null,
                'outputs' => [],
                'unsupported' => [],
                'snapshots' => [],
                'snapshots_omitted' => 0,
            ];
        }
    }

    /**
     * The app's executors, with flow memory that starts empty for this run.
     *
     * The other engines run each graph in its own process, so theirs always
     * does. The package's Laravel default is the app's cache, where a builder's
     * trial run leaves records the judged run would then add to. A `subflow`
     * inherits these bindings; a `subgraph` builds its own from the deps.
     */
    private function executors(): ExecutorRegistry
    {
        $deps = new ExecutorDeps(
            http: app(HttpClient::class),
            llm: app(LlmClient::class),
            tools: app(ToolInvoker::class),
            vectors: app(VectorStore::class),
            notifier: app(Notifier::class),
            memory: new ArrayStore,
            data: new ArrayStore,
        );

        // bind(), not bindMany(): the graph may use any alias of these kinds.
        return app(ExecutorRegistry::class)->fork()
            ->bind('memory_store', new MemoryStoreExecutor($deps->memory))
            ->bind('data_store', new DataStoreExecutor($deps->data))
            ->bind('subgraph', new SubgraphExecutor($deps));
    }
}
