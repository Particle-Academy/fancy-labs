<?php

declare(strict_types=1);

namespace App\Flow;

use App\Flow\Nodes\LabAssertExecutor;
use App\Flow\Nodes\LabFixtureExecutor;
use App\Flow\Nodes\LabGateExecutor;
use App\Flow\Nodes\LabScoreExecutor;
use App\Flow\Nodes\LabSnapshotExecutor;
use FancyFlow\ExecutorRegistry;
use FancyFlow\NodeKindRegistry;
use FancyFlow\Registry\ConfigField;
use FancyFlow\Registry\NodeKind;
use FancyFlow\Schema\PortDescriptor;

/**
 * The lab's own node kinds — the HOST half of what flabs exists to test.
 *
 * Five of them, and they are not filler. Each one deliberately exercises a
 * declaration surface that failed in production this week, so that "the agent
 * built a flow using custom nodes" means something sharper than "a custom kind
 * was registered":
 *
 * | kind           | the surface it puts under load                              |
 * |----------------|-------------------------------------------------------------|
 * | `lab_fixture`  | a plain static `outputShape` — the ordinary case             |
 * | `lab_assert`   | NAMED PORTS WITH NO `out` — the shape that silently stopped  |
 * |                | delivering when the engine could not see host kinds          |
 * | `lab_score`    | a CLOSURE `outputShape` — config-dependent, serialises as    |
 * |                | `"dynamic"`, which an authoring agent cannot use             |
 * | `lab_snapshot` | `outputShape: []` — DECLARES it emits nothing, which is a    |
 * |                | different claim from not declaring at all                    |
 * | `lab_gate`     | `pausesForHuman` — the run parks, and the agent has to know  |
 * |                | that from the declaration rather than by running it          |
 *
 * `lab_assert` is the important one. Before `fancy-flow-php` 0.44.0 a host kind
 * declaring `pass`/`fail` and returning a plain value published a single `out`,
 * so every edge leaving it delivered NOTHING — no failure, no warning, and a
 * downstream template that was completely correct rendering empty. A lab whose
 * custom nodes all declared `out` would have passed straight over it.
 */
final class LabNodes
{
    /** Register the lab's kinds into a registry (host kinds win, so call last). */
    public static function registerKinds(NodeKindRegistry $kinds): NodeKindRegistry
    {
        foreach (self::kinds() as $kind) {
            $kinds->register($kind);
        }

        return $kinds;
    }

    /** Bind the lab's executors. */
    public static function registerExecutors(ExecutorRegistry $executors): ExecutorRegistry
    {
        return $executors
            ->bind('lab_fixture', new LabFixtureExecutor)
            ->bind('lab_assert', new LabAssertExecutor)
            ->bind('lab_score', new LabScoreExecutor)
            ->bind('lab_snapshot', new LabSnapshotExecutor)
            ->bind('lab_gate', new LabGateExecutor);
    }

    /** @return list<NodeKind> */
    public static function kinds(): array
    {
        return [
            new NodeKind(
                name: 'lab_fixture',
                category: 'data',
                label: 'Lab Fixture',
                description: 'Load a named fixture dataset into the flow. The lab\'s stand-in for a real data source, so a scenario is reproducible without a network.',
                icon: '🧪',
                configSchema: [
                    new ConfigField(
                        type: 'select',
                        key: 'fixture',
                        label: 'Fixture',
                        required: true,
                        description: 'Which fixture dataset to load.',
                        options: [
                            ['value' => 'customers', 'label' => 'Customers (5 rows)'],
                            ['value' => 'orders', 'label' => 'Orders (12 rows)'],
                            ['value' => 'empty', 'label' => 'Empty (0 rows)'],
                        ],
                    ),
                ],
                defaultConfig: ['fixture' => 'customers'],
                sideEffects: 'none',
                // A plain static shape: the ordinary case, and the baseline the
                // other four are measured against.
                outputShape: [
                    ['path' => 'rows', 'type' => 'array', 'description' => 'The fixture rows.'],
                    ['path' => 'count', 'type' => 'number', 'description' => 'How many rows loaded.'],
                    ['path' => 'fixture', 'type' => 'string', 'description' => 'The fixture name, echoed back.'],
                ],
            ),

            new NodeKind(
                name: 'lab_assert',
                category: 'logic',
                label: 'Lab Assert',
                description: 'Assert an expectation about the data flowing through, and route on the answer. Both `pass` and `fail` retain the original input in `value`; downstream can read `{{ in.value.results }}`. It publishes NO `out` port, which is deliberate.',
                icon: '⚖️',
                configSchema: [
                    new ConfigField(
                        type: 'text',
                        key: 'expression',
                        label: 'Expression',
                        required: true,
                        description: 'A `{{ }}` dot-path whose value is tested for truthiness.',
                        example: '{{ in.count }}',
                    ),
                    new ConfigField(
                        type: 'text',
                        key: 'expectation',
                        label: 'Expectation',
                        description: 'Prose stating what SHOULD be true. Recorded on the result so a reviewer compares against a claim made in advance, not one written afterwards.',
                        example: 'the fixture loaded at least one row',
                    ),
                ],
                // NAMED PORTS, NO `out`. The shape that broke silently.
                outputs: [new PortDescriptor('pass'), new PortDescriptor('fail')],
                sideEffects: 'none',
                outputShape: [
                    ['path' => 'passed', 'type' => 'boolean', 'description' => 'Whether the assertion held.'],
                    ['path' => 'actual', 'type' => 'string', 'description' => 'The resolved value, as text.'],
                    ['path' => 'expectation', 'type' => 'string', 'description' => 'The expectation, echoed for the report.'],
                    ['path' => 'value', 'type' => 'any', 'description' => 'The unchanged input on `in`, on both pass and fail; null when no input arrived. For example, after asserting `{{ in.count }}`, read the records downstream with `{{ in.value.results }}`.'],
                ],
            ),

            new NodeKind(
                name: 'lab_score',
                category: 'ai',
                label: 'Lab Score',
                description: 'Score the incoming value against a rubric. The fields it emits DEPEND ON THE RUBRIC — one field per criterion — so its shape cannot be written down statically.',
                icon: '📊',
                configSchema: [
                    new ConfigField(
                        type: 'json',
                        key: 'criteria',
                        label: 'Criteria',
                        required: true,
                        description: 'A list of criterion names. Each becomes a field on the output.',
                        example: '["accuracy", "completeness"]',
                    ),
                ],
                defaultConfig: ['criteria' => ['accuracy']],
                sideEffects: 'none',
                // A CLOSURE. Serialises to `"dynamic"` in a JSON manifest, which
                // is exactly why `describe_node_kind` has to RESOLVE it against
                // the node's real config rather than hand the marker to an agent.
                outputShape: static function (array $config): array {
                    $fields = [
                        ['path' => 'total', 'type' => 'number', 'description' => 'Sum of every criterion score.'],
                        ['path' => 'criteria', 'type' => 'array', 'description' => 'The criteria that were scored.'],
                    ];

                    foreach (self::criteriaOf($config) as $name) {
                        $fields[] = [
                            'path' => 'scores.'.$name,
                            'type' => 'number',
                            'description' => 'Score for the "'.$name.'" criterion.',
                        ];
                    }

                    return $fields;
                },
            ),

            new NodeKind(
                name: 'lab_snapshot',
                category: 'output',
                label: 'Lab Snapshot',
                description: 'Record what reached the node as a named snapshot for the run report: the `in` value when only `in` delivered, otherwise every input keyed by handle. A terminal node: it DECLARES that it emits no addressable fields.',
                icon: '📸',
                configSchema: [
                    new ConfigField(
                        type: 'text',
                        key: 'label',
                        label: 'Label',
                        required: true,
                        description: 'What this snapshot is called in the report.',
                        example: 'after-normalisation',
                    ),
                ],
                // `idempotent`, not `none`: it writes. A durable retry may repeat
                // it safely, which is a different claim from having no effect.
                sideEffects: 'idempotent',
                // `[]` DECLARES "emits nothing" — a different claim from `null`,
                // which means nobody has said. An agent must not read them alike.
                outputShape: [],
            ),

            new NodeKind(
                name: 'lab_gate',
                category: 'human',
                label: 'Lab Gate',
                description: 'Park the run until a person confirms. The lab uses it to prove an agent-authored flow can be resumed, not only started.',
                icon: '✋',
                configSchema: [
                    new ConfigField(
                        type: 'textarea',
                        key: 'question',
                        label: 'Question',
                        required: true,
                        description: 'What the human is being asked.',
                        rows: 2,
                    ),
                ],
                outputs: [new PortDescriptor('approved'), new PortDescriptor('denied')],
                // Readable WITHOUT running the graph, which is the point: a host
                // learns it needs a resume path before the first run parks
                // itself forever.
                pausesForHuman: 'approval',
                sideEffects: 'none',
                outputShape: [
                    ['path' => 'approved', 'type' => 'boolean', 'description' => 'The decision.'],
                    ['path' => 'question', 'type' => 'string', 'description' => 'What was asked.'],
                ],
            ),
        ];
    }

    /**
     * The criteria a `lab_score` config names.
     *
     * Shared by the kind's `outputShape` closure and the executor, deliberately:
     * a node that DECLARES `scores.accuracy` and then emits something else is
     * the failure the declaration exists to prevent, and two readings of one
     * config is how that happens.
     *
     * @param  array<string,mixed>  $config
     * @return list<string>
     */
    public static function criteriaOf(array $config): array
    {
        $criteria = $config['criteria'] ?? [];

        if (is_string($criteria)) {
            $decoded = json_decode($criteria, true);
            $criteria = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($criteria)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn ($c) => is_string($c) ? $c : null, $criteria),
        ));
    }
}
