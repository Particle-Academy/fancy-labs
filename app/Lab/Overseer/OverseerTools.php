<?php

declare(strict_types=1);

namespace App\Lab\Overseer;

use App\Lab\Docs\DocTools;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\FlowKinds;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestPresenter;
use App\Lab\Tests\TestSpec;
use Illuminate\Support\Facades\DB;
use Prism\Prism\Facades\Tool;
use Throwable;

/**
 * What the Overseer can do — and, more importantly, what it cannot.
 *
 * ## It writes tests INTO THE LABS
 *
 * `draft_document_test` and `draft_flow_test` insert into `lab_tests`, the same
 * table the Documents and Flow labs list and launch from. There is no Overseer
 * store and no Overseer page: a test it drafts appears in the lab that runs it,
 * which is where a person looks for it. (It used to write to a table and page of
 * its own, and nothing it set up ever appeared in either lab.)
 *
 * ## Every description states its COST
 *
 * A model routes on tool descriptions far more often than it re-reads a system
 * prompt, so the cheapest steering available is telling it which calls are free.
 *
 * ## What is deliberately absent
 *
 * - **Requesting approval, approving, launching.** A person does all three on
 *   the test's own page. An agent that can approve its own draft makes the gate
 *   decorative.
 * - **Any writer or engine.** It cannot produce a document or run a graph. A
 *   coordinator that can build the artifact under judgement is an author.
 * - **Any scoring tool.** It never sees a verdict it could have influenced.
 * - **Any write to the stack or the run history.** It reads both.
 * - **Deleting anything.** Removing a test destroys its runs and what they
 *   wrote, and that is a person's call.
 * - **`file_finding`.** It can PROPOSE a finding; filing is a human action.
 *
 * Adapted from prism's Overseer, including the last one — which they identified
 * as the gap they would close if building it again.
 */
final class OverseerTools
{
    public function __construct(
        private readonly LabTests $tests = new LabTests,
    ) {}

    /** @return list<object> */
    public function all(): array
    {
        return [
            $this->listWriters(),
            $this->listFlowKinds(),
            $this->listReferences(),
            $this->draftDocumentTest(),
            $this->reviseDocumentTest(),
            $this->draftFlowTest(),
            $this->reviseFlowTest(),
            $this->setTestLanes(),
            $this->listTests(),
            $this->runHistory(),
            $this->proposeFinding(),
        ];
    }

    private function listWriters(): object
    {
        return Tool::as('list_writers')
            ->for(
                'The document writers the Documents lab can put under test, with the kind each produces. '
                .'FREE AND FAST — check this before assuming a format is unsupported.'
            )
            ->using(function (): string {
                $lines = [];

                foreach (DocTools::KINDS as $kind) {
                    $lines[] = sprintf(
                        '%s — %s, writes .%s, schema tool: describe_%s_schema',
                        $kind,
                        DocTools::packageFor($kind),
                        DocTools::extensionFor($kind),
                        $kind,
                    );
                }

                return implode("\n", $lines);
            });
    }

    private function listFlowKinds(): object
    {
        return Tool::as('list_flow_kinds')
            ->for(
                'Every node kind the Flow lab can require a graph to use, by the BARE name a flow test must '
                .'use, grouped by category. FREE AND FAST — read it before naming kinds in draft_flow_test.'
            )
            ->using(static function (): string {
                $lines = [];
                $category = null;

                foreach (FlowKinds::catalogue() as $row) {
                    if ($row['category'] !== $category) {
                        $category = $row['category'];
                        $lines[] = "\n[{$category}]";
                    }
                    $lines[] = "{$row['name']} — {$row['label']}";
                }

                return ltrim(implode("\n", $lines));
            });
    }

    private function listReferences(): object
    {
        return Tool::as('list_references')
            ->for(
                'Images a person pasted as inspiration, with the description written from each one. '
                .'FREE AND FAST. The builders never see these images — only the descriptions you fold '
                .'into a test. Read them before drafting so the test asks for craft that was actually shown.'
            )
            ->using(function (): string {
                $rows = DB::table('overseer_references')->orderByDesc('id')->limit(10)->get();

                if ($rows->isEmpty()) {
                    return 'No reference images have been pasted.';
                }

                return $rows->map(fn (object $r): string => sprintf(
                    "#%d (%s)\n%s",
                    $r->id,
                    $r->description === null ? 'NOT YET DESCRIBED: '.($r->description_error ?? 'pending') : 'described',
                    $r->description ?? '(no description — do not cite this one)',
                ))->implode("\n\n");
            });
    }

    private function draftDocumentTest(): object
    {
        return Tool::as('draft_document_test')
            ->for(
                'Write a new test for the DOCUMENTS lab. CHEAP: a row, a digest and one starter lane, no model '
                .'call. It appears in the Documents lab at once, as a draft. A person requests approval, approves '
                .'and runs it on the test\'s own page; you cannot. Both expectations must be written NOW, before '
                .'anything runs. Set its lanes with set_test_lanes.'
            )
            ->withStringParameter('title', 'A short name for the test.')
            ->withStringParameter('kind', 'One of: '.implode(', ', DocTools::KINDS).'.')
            ->withStringParameter('brief', 'What the agent is asked to produce. Include the data it must use.')
            ->withStringParameter('structural', 'What must be TRUE OF THE FILE for it to pass a machine check.')
            ->withStringParameter('semantic', 'What a person would have to see for this to be worth sending.')
            ->withStringParameter('reference_ids', 'Comma-separated ids from list_references, or empty.', required: false)
            ->using(function (string $title, string $kind, string $brief, string $structural, string $semantic, string $reference_ids = ''): string {
                return $this->store(null, new TestSpec(
                    lab: TestSpec::LAB_DOCUMENTS,
                    title: $title,
                    brief: $brief,
                    structural: $structural,
                    semantic: $semantic,
                    kind: $kind,
                    referenceIds: self::ids($reference_ids),
                ));
            });
    }

    private function reviseDocumentTest(): object
    {
        return Tool::as('revise_document_test')
            ->for(
                'Supersede a DOCUMENTS test with a corrected revision. CHEAP. Its lanes carry over. An approved '
                .'test is frozen so a verdict stays attached to the words that produced it: draft a new one instead.'
            )
            ->withNumberParameter('id', 'The test to supersede.')
            ->withStringParameter('title', 'A short name for the test.')
            ->withStringParameter('kind', 'One of: '.implode(', ', DocTools::KINDS).'.')
            ->withStringParameter('brief', 'What the agent is asked to produce.')
            ->withStringParameter('structural', 'What must be true of the file.')
            ->withStringParameter('semantic', 'What a person would have to see.')
            ->withStringParameter('reference_ids', 'Comma-separated ids, or empty.', required: false)
            ->using(function (int|float $id, string $title, string $kind, string $brief, string $structural, string $semantic, string $reference_ids = ''): string {
                return $this->store((int) $id, new TestSpec(
                    lab: TestSpec::LAB_DOCUMENTS,
                    title: $title,
                    brief: $brief,
                    structural: $structural,
                    semantic: $semantic,
                    kind: $kind,
                    referenceIds: self::ids($reference_ids),
                ));
            });
    }

    private function draftFlowTest(): object
    {
        return Tool::as('draft_flow_test')
            ->for(
                'Write a new test for the FLOW lab: a workflow the agent must build with fancy-flow. CHEAP: a '
                .'row, a digest and one starter lane, no model call. It appears in the Flow lab at once, as a '
                .'draft. A person requests approval, approves and runs it on the test\'s own page; you cannot. '
                .'Describe the GOAL, not the graph -- a brief that spells out nodes tests nothing about whether '
                .'the tools are usable. State the payload shape in the brief AND give that payload as input_json: '
                .'a flow run with no input starves the graph and the verdict blames the agent.'
            )
            ->withStringParameter('title', 'A short name for the test.')
            ->withStringParameter('brief', 'What the workflow must accomplish, in a person\'s words, with its input payload shape.')
            ->withStringParameter('structural', 'What a correct GRAPH looks like: the shape a machine check can confirm.')
            ->withStringParameter('semantic', 'What correct BEHAVIOUR looks like when the graph runs on the input.')
            ->withStringParameter('input_json', 'The JSON object the run starts with -- the payload the brief describes. "{}" only if it needs none.')
            ->withStringParameter('must_use_kinds', 'Comma-separated BARE kind names from list_flow_kinds that the graph must use, or empty.', required: false)
            ->withBooleanParameter('expects_pause', 'True if a correct run must pause for a person (a human gate).', required: false)
            ->withStringParameter('reference_ids', 'Comma-separated ids from list_references, or empty.', required: false)
            ->using(function (string $title, string $brief, string $structural, string $semantic, string $input_json, string $must_use_kinds = '', bool $expects_pause = false, string $reference_ids = ''): string {
                $input = self::input($input_json);

                if (is_string($input)) {
                    return $input;
                }

                return $this->store(null, new TestSpec(
                    lab: TestSpec::LAB_FLOW,
                    title: $title,
                    brief: $brief,
                    structural: $structural,
                    semantic: $semantic,
                    mustUseKinds: self::names($must_use_kinds),
                    expectsPause: $expects_pause,
                    referenceIds: self::ids($reference_ids),
                    input: $input,
                ));
            });
    }

    private function reviseFlowTest(): object
    {
        return Tool::as('revise_flow_test')
            ->for(
                'Supersede a FLOW test with a corrected revision. CHEAP. Its lanes carry over. An approved test '
                .'is frozen: draft a new one instead.'
            )
            ->withNumberParameter('id', 'The test to supersede.')
            ->withStringParameter('title', 'A short name for the test.')
            ->withStringParameter('brief', 'What the workflow must accomplish.')
            ->withStringParameter('structural', 'What a correct graph looks like.')
            ->withStringParameter('semantic', 'What correct behaviour looks like.')
            ->withStringParameter('input_json', 'The JSON object the run starts with.')
            ->withStringParameter('must_use_kinds', 'Comma-separated bare kind names, or empty.', required: false)
            ->withBooleanParameter('expects_pause', 'True if a correct run must pause for a person.', required: false)
            ->withStringParameter('reference_ids', 'Comma-separated ids, or empty.', required: false)
            ->using(function (int|float $id, string $title, string $brief, string $structural, string $semantic, string $input_json, string $must_use_kinds = '', bool $expects_pause = false, string $reference_ids = ''): string {
                $input = self::input($input_json);

                if (is_string($input)) {
                    return $input;
                }

                return $this->store((int) $id, new TestSpec(
                    lab: TestSpec::LAB_FLOW,
                    title: $title,
                    brief: $brief,
                    structural: $structural,
                    semantic: $semantic,
                    mustUseKinds: self::names($must_use_kinds),
                    expectsPause: $expects_pause,
                    referenceIds: self::ids($reference_ids),
                    input: $input,
                ));
            });
    }

    private function setTestLanes(): object
    {
        return Tool::as('set_test_lanes')
            ->for(
                'Set the lanes a test runs on, replacing its current lanes, in order. CHEAP: rows only, nothing '
                .'runs. Allowed at any status -- lanes are how a test is run, not what it asks, so this never '
                .'touches approval. Each lane is a runtime and a builder: a model, or a control (a flow test\'s '
                .'reference graph, or a documents kind\'s premium/plain reference). You cannot RUN lanes; a '
                .'person runs one, or queues several, on the test\'s page.'
            )
            ->withNumberParameter('id', 'The test.')
            ->withStringParameter('lanes', 'Comma-separated lanes: "runtime:model" (e.g. "node:claude-haiku-4-5-20251001") or '
                .'"runtime:reference:graph" (flow) / "runtime:reference:premium|plain" (documents). Runtimes: flow '
                .implode('/', LaneCatalog::RUNTIMES[TestSpec::LAB_FLOW]).', documents '.implode('/', LaneCatalog::RUNTIMES[TestSpec::LAB_DOCUMENTS])
                .'. Models: '.implode(', ', array_keys(LaneCatalog::MODELS)).'.')
            ->using(function (int|float $id, string $lanes): string {
                try {
                    $set = (new TestLanes)->replace((int) $id, LaneCatalog::parse($lanes));
                } catch (Throwable $e) {
                    return 'Rejected, the lanes were not changed: '.$e->getMessage();
                }

                return sprintf(
                    "Test #%d now runs on %d lane(s), in this order:\n%s",
                    (int) $id,
                    count($set),
                    implode("\n", array_map(static fn (array $l): string => "{$l['position']}. {$l['label']}", $set)),
                );
            });
    }

    private function listTests(): object
    {
        return Tool::as('list_tests')
            ->for('Tests in the labs, with status, revision, digest and each lane with how it last ran. FREE AND FAST. Pass a lab to narrow it.')
            ->withStringParameter('lab', 'documents, flow, or empty for both.', required: false)
            ->using(function (string $lab = ''): string {
                $rows = trim($lab) === '' ? $this->tests->recent(30) : $this->tests->forLab(trim($lab));

                if ($rows === []) {
                    return 'No tests yet.';
                }

                $presenter = new TestPresenter;

                return implode("\n", array_map(static function (array $t) use ($presenter): string {
                    $summary = $presenter->summary($t);
                    $lanes = array_map(
                        static fn (array $l): string => $l['label'].'='.($l['latest']['status'] ?? 'never run'),
                        $summary['lanes'],
                    );

                    return sprintf(
                        '#%d [%s] %s lab — %s%s%s, rev %d, digest %s, %s | lanes: %s',
                        $t['id'],
                        $t['status'],
                        $t['lab'],
                        $t['title'],
                        $t['kind'] === null ? '' : ' ('.$t['kind'].')',
                        $t['slug'] === null ? '' : ' ['.$t['slug'].']',
                        $t['revision'],
                        substr((string) $t['digest'], 0, 12),
                        $t['url'],
                        implode(', ', $lanes),
                    );
                }, $rows));
            });
    }

    private function runHistory(): object
    {
        return Tool::as('run_history')
            ->for(
                'What tests have actually produced, newest first: every lane run with its verdicts and THE '
                .'PACKAGE VERSIONS it ran against. FREE AND FAST. Read this before concluding anything about a '
                .'package: a verdict without its stack cannot tell a package that improved from a model that '
                .'got luckier, and a lane without its runtime cannot tell a writer from its twin.'
            )
            ->withNumberParameter('test_id', 'A test to narrow to, or 0 for every test.', required: false)
            ->using(static function (int|float $test_id = 0): string {
                $query = DB::table('lab_lanes')
                    ->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
                    ->orderByDesc('lab_lanes.id')
                    ->limit(25)
                    ->select('lab_lanes.*', 'lab_runs.test_id', 'lab_runs.lab as run_lab', 'lab_runs.guidance', 'lab_runs.mode');

                if ((int) $test_id > 0) {
                    $query->where('lab_runs.test_id', (int) $test_id);
                }

                $rows = $query->get();

                if ($rows->isEmpty()) {
                    return 'No runs recorded yet.';
                }

                return $rows->map(static function (object $l): string {
                    $lane = LabRuns::shapeLane($l, (string) $l->run_lab);
                    $stack = $lane['stack'] ?? [];
                    $packages = array_filter([
                        isset($stack['writer']['name']) ? $stack['writer']['name'].'@'.($stack['writer']['version'] ?? '?') : null,
                        isset($stack['engine']['name']) ? $stack['engine']['name'].'@'.($stack['engine']['version'] ?? '?') : null,
                    ]);

                    return sprintf(
                        '%s | test #%d run #%d (%s) | %s | %s | structural=%s semantic=%s%s%s',
                        $lane['finished_at'] ?? $lane['started_at'] ?? 'queued',
                        (int) $l->test_id,
                        $lane['run_id'],
                        $l->mode,
                        $lane['label'],
                        $lane['status'],
                        $lane['structural'] ?? '-',
                        $lane['semantic'] ?? '-',
                        $packages === [] ? '' : ' | '.implode(', ', $packages),
                        $l->guidance === null ? '' : ' | STEERED: '.$l->guidance,
                    );
                })->implode("\n");
            });
    }

    private function proposeFinding(): object
    {
        return Tool::as('propose_finding')
            ->for(
                'PROPOSE something the lab appears to have found, for a person to file or discard. '
                .'This does NOT file anything. Not for routine passes -- a test going green is not a '
                .'finding. Propose when a result says something about a PACKAGE that a person should act on.'
            )
            ->withStringParameter('claim', 'One sentence: what appears to be true.')
            ->withStringParameter('evidence', 'What you are relying on. Name the run or observation.')
            ->withStringParameter('why_it_matters', 'What breaks for a consumer if this is real.')
            ->using(static fn (string $claim, string $evidence, string $why_it_matters): string => "Proposed, not filed. A person decides:\n\nCLAIM: {$claim}\nEVIDENCE: {$evidence}\nWHY IT MATTERS: {$why_it_matters}");
    }

    /** Draft or revise, and answer in words the model can act on. */
    private function store(?int $supersedes, TestSpec $spec): string
    {
        $errors = $spec->errors($spec->lab === TestSpec::LAB_FLOW ? FlowKinds::bare() : []);

        if ($errors !== []) {
            return "Rejected, nothing was written:\n- ".implode("\n- ", $errors);
        }

        try {
            $row = $supersedes === null
                ? $this->tests->draft($spec, 'overseer')
                : $this->tests->revise($supersedes, $spec);
        } catch (Throwable $e) {
            return 'Rejected: '.$e->getMessage();
        }

        $lab = $row['lab'] === TestSpec::LAB_DOCUMENTS ? 'Documents lab (/docs)' : 'Flow lab (/)';
        $lanes = array_map(static fn (array $l): string => $l['label'], (new TestLanes)->forTest($row['id']));

        return sprintf(
            "%s test #%d (revision %d) in the %s, status %s, digest %s.%s\n"
            ."Its lanes: %s. Change them with set_test_lanes.\n"
            .'It is reviewed at %s, where a person requests approval, approves and runs it. You cannot.',
            $supersedes === null ? 'Drafted' : 'Revised as',
            $row['id'],
            $row['revision'],
            $lab,
            $row['status'],
            substr((string) $row['digest'], 0, 12),
            $supersedes === null ? '' : " #{$supersedes} is superseded.",
            implode(', ', $lanes),
            $row['url'],
        );
    }

    /** @return array<string,mixed>|string the decoded input, or why it was rejected */
    private static function input(string $json): array|string
    {
        $decoded = json_decode(trim($json) === '' ? '{}' : $json, true);

        // A JSON list is not a payload a trigger can be seeded with.
        return is_array($decoded) && ($decoded === [] || ! array_is_list($decoded))
            ? $decoded
            : 'Rejected, nothing was written: input_json must be a JSON object.';
    }

    /** @return list<int> */
    private static function ids(string $csv): array
    {
        return array_values(array_filter(array_map(
            static fn (string $s): int => (int) trim($s),
            trim($csv) === '' ? [] : explode(',', $csv),
        )));
    }

    /** @return list<string> */
    private static function names(string $csv): array
    {
        return array_values(array_filter(array_map(
            static fn (string $s): string => trim($s),
            trim($csv) === '' ? [] : explode(',', $csv),
        ), static fn (string $s): bool => $s !== ''));
    }
}
