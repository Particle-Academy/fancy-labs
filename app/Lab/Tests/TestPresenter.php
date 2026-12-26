<?php

declare(strict_types=1);

namespace App\Lab\Tests;

use App\Lab\Docs\DocTools;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use Illuminate\Support\Facades\DB;

/**
 * How a test reads to a page: ONE shape, wherever it is shown.
 *
 * The labs' list pages, the test page and the Overseer all used to map tests
 * into shapes of their own -- camelCase here, snake_case there, the built-ins in
 * a third -- with a TypeScript type per page to match. A field added to a test
 * then reached some of them. This is the one place a test becomes props.
 */
final class TestPresenter
{
    public function __construct(
        private readonly LabTests $tests = new LabTests,
        private readonly TestLanes $lanes = new TestLanes,
        private readonly LabRuns $runs = new LabRuns,
        private readonly LaneCatalog $catalog = new LaneCatalog,
    ) {}

    /**
     * A test as a lab's list shows it: the spec, its gate, its lanes and how
     * each last ran.
     *
     * @param  array<string,mixed>  $test
     * @return array<string,mixed>
     */
    public function summary(array $test): array
    {
        $latest = $this->runs->latestByTestLane($test['id']);

        return self::spec($test) + [
            'runHistory' => $this->history($test['id']),
            'lanes' => array_map(static fn (array $lane): array => $lane + [
                'latest' => isset($latest[$lane['id']]) ? self::laneResult($latest[$lane['id']]) : null,
            ], $this->lanes->forTest($test['id'])),
        ];
    }

    /**
     * Everything the test page needs.
     *
     * @param  array<string,mixed>  $test
     * @return array<string,mixed>
     */
    public function page(array $test): array
    {
        $lab = (string) $test['lab'];
        $latest = $this->runs->latestByTestLane($test['id']);
        $required = LabRuns::requiredKinds($test);
        $digestIntact = hash_equals((string) $test['digest'], LabTests::specOf($test)->digest());

        return [
            'test' => self::spec($test),
            'digestIntact' => $digestIntact,
            'canRun' => $test['status'] === LabTests::STATUS_APPROVED && $digestIntact,
            'approval' => self::approval($test),
            // Refusals are computed per lane BEFORE anything runs, so a person
            // sees "rust cannot run llm_call" next to that lane rather than as a
            // failed run.
            'lanes' => array_map(fn (array $lane): array => $lane + [
                'refusal' => $this->catalog->refusal($lab, $lane, $required),
                'latest' => isset($latest[$lane['id']]) ? self::laneResult($latest[$lane['id']]) : null,
            ], $this->lanes->forTest($test['id'])),
            'catalog' => [
                'runtimes' => LaneCatalog::RUNTIMES[$lab] ?? [],
                'models' => array_map(
                    static fn (string $id, string $label): array => ['id' => $id, 'label' => $label],
                    array_keys(LaneCatalog::MODELS),
                    LaneCatalog::MODELS,
                ),
                'references' => array_map(
                    static fn (string $id, string $label): array => ['id' => $id, 'label' => $label],
                    array_keys(LaneCatalog::REFERENCES[$lab] ?? []),
                    LaneCatalog::REFERENCES[$lab] ?? [],
                ),
                // A flow control needs the test's own reference graph; a
                // documents control is the kind's reference, always present.
                'canReference' => $lab === TestSpec::LAB_DOCUMENTS || $test['reference_graph'] !== null,
                'starter' => LaneCatalog::starter(),
            ],
            'runs' => $this->runs->forTest($test['id']),
            'runHistory' => $this->history($test['id']),
            'references' => $this->references($test['reference_ids']),
            'chain' => $this->chain($test),
        ];
    }

    /**
     * Who approved the test, and when. Null until it is approved.
     *
     * `recorded` is false for an approval made before approvers were recorded
     * (2026-11-07) -- the page says "not recorded" rather than implying nobody
     * did. An approver whose account has since gone keeps their id.
     *
     * `agent` is set when an AGENT approved a zero-paid test under the owner's
     * ruling (LabTests::AGENT_APPROVAL_RULING): the agent and the ruling ids.
     *
     * @param  array<string,mixed>  $test
     * @return array{approvedAt:string|null, recorded:bool, approvedBy:array{id:int,name:string|null,email:string|null}|null, agent:array{name:string, ruling:array<string,string>|null}|null}|null
     */
    public static function approval(array $test): ?array
    {
        $at = $test['approved_at'] ?? null;
        $by = isset($test['approved_by']) ? (int) $test['approved_by'] : null;
        $agent = isset($test['approved_by_agent']) && $test['approved_by_agent'] !== null
            ? ['name' => (string) $test['approved_by_agent'], 'ruling' => is_array($test['approval_ruling'] ?? null) ? $test['approval_ruling'] : null]
            : null;

        if ($at === null && $by === null) {
            return null;
        }

        $user = $by === null ? null : DB::table('users')->where('id', $by)->first(['name', 'email']);

        return [
            'approvedAt' => $at === null ? null : (string) $at,
            'recorded' => $by !== null || $agent !== null,
            'agent' => $agent,
            'approvedBy' => $by === null ? null : [
                'id' => $by,
                'name' => $user?->name,
                'email' => $user?->email,
            ],
        ];
    }

    /**
     * The spec half, shared by every surface.
     *
     * @param  array<string,mixed>  $test
     * @return array<string,mixed>
     */
    public static function spec(array $test): array
    {
        $lab = (string) $test['lab'];

        return [
            'id' => $test['id'],
            'key' => $test['key'],
            'slug' => $test['slug'],
            'lab' => $lab,
            'title' => $test['title'],
            'kind' => $test['kind'],
            'package' => $lab === TestSpec::LAB_DOCUMENTS && in_array($test['kind'], DocTools::KINDS, true)
                ? DocTools::packageFor((string) $test['kind'])
                : null,
            'brief' => $test['brief'],
            'structural' => $test['structural'],
            'semantic' => $test['semantic'],
            'mustUseKinds' => $test['must_use_kinds'],
            'expectsPause' => $test['expects_pause'],
            // An OBJECT, empty or not. PHP encodes an empty array as `[]`, which
            // told a reader a flow run starts with a list.
            'input' => $test['input'] === [] ? new \stdClass : $test['input'],
            'hasReferenceGraph' => $test['reference_graph'] !== null,
            'referenceIds' => $test['reference_ids'],
            'status' => $test['status'],
            // Set only on a test retired by LabTests::supersedeBy (lab:supersede / the
            // page's action): what replaced it and the audited reason.
            'supersededBy' => $test['status'] === LabTests::STATUS_SUPERSEDED ? (new LabTests)->supersededBy((int) $test['id']) : null,
            'revision' => $test['revision'],
            'author' => $test['author'],
            'digest' => $test['digest'],
            'createdAt' => $test['created_at'],
            'url' => $test['url'],
        ];
    }

    /**
     * A lane run, trimmed to what a lane row shows.
     *
     * @param  array<string,mixed>  $lane
     * @return array<string,mixed>
     */
    public static function laneResult(array $lane): array
    {
        return [
            'id' => $lane['id'],
            'runId' => $lane['run_id'],
            'status' => $lane['status'],
            'label' => $lane['label'],
            'score' => ($lane['report']['site']['judged'] ?? false) && is_numeric($lane['report']['site']['score'] ?? null)
                ? (float) $lane['report']['site']['score'] : null,
            // The builder that PRODUCED this result. The lane may have been
            // edited since, and a control's result credits no model.
            'builder' => $lane['builder'],
            'structural' => $lane['structural'],
            'semantic' => $lane['semantic'],
            // What the graph actually used, so coverage credits what was BUILT
            // rather than what the test required.
            'kindsUsed' => array_values(array_map('strval', (array) ($lane['report']['kinds_used'] ?? []))),
            'learningId' => $lane['report']['learning_id'] ?? null,
            'finishedAt' => $lane['finished_at'],
            'url' => '/runs/'.$lane['run_id'].'?lane='.$lane['id'],
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<string,mixed>>
     */
    private function references(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('overseer_references')
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get()
            ->map(static fn (object $r): array => [
                'id' => (int) $r->id,
                'url' => '/lab/overseer/reference/'.$r->id.'/image',
                'description' => $r->description,
                'error' => $r->description_error,
            ])
            ->all();
    }

    private function history(int $testId): array
    {
        $history = $this->runs->history($testId);
        if ($history['latest'] !== null) {
            $run = $history['latest'];
            $history['latest'] = ['id' => $run['id'], 'url' => $run['url'], 'state' => $run['state'],
                'startedAt' => $run['started_at'], 'finishedAt' => $run['finished_at'],
                'outcome' => self::runOutcome($run), 'lanes' => array_map(self::laneResult(...), $run['lanes'])];
        }

        return $history;
    }

    /** Summarize only this run, including unlinked lanes; approval is a separate fact. */
    private static function runOutcome(array $run): array
    {
        $counts = array_fill_keys(['passed', 'failed', 'builder_failed', 'unjudged', 'cancelled', 'running', 'queued'], 0);
        foreach ($run['lanes'] as $lane) {
            $status = match ($lane['status']) {
                'clean' => 'passed',
                'failed', 'cancelled', 'running', 'queued' => $lane['status'],
                default => 'unjudged',
            };
            $site = $lane['report']['site'] ?? [];
            $reason = $site['not_judged_because'] ?? null;
            if ($status === 'unjudged' && $lane['builder'] === 'model' && ! ($site['judged'] ?? false)
                && is_string($reason) && (str_starts_with($reason, 'Builder ') || $reason === 'Page refused: page_unfinished.')) {
                $status = 'builder_failed';
            }
            $counts[$status]++;
        }
        // An unfinished run cannot claim a final pass. Mixed settled results
        // retain every count, so a clean control cannot conceal a failed build.
        foreach (['running', 'queued', 'failed', 'builder_failed', 'unjudged', 'cancelled', 'passed'] as $status) {
            if ($counts[$status] > 0) {
                return ['status' => $status, 'counts' => $counts];
            }
        }

        return ['status' => 'unjudged', 'counts' => $counts];
    }

    /**
     * The revisions this one superseded, newest first.
     *
     * @param  array<string,mixed>  $test
     * @return list<array<string,mixed>>
     */
    private function chain(array $test): array
    {
        $chain = [];
        $cursor = $test['supersedes_id'];

        while ($cursor !== null) {
            $row = DB::table('lab_tests')->find($cursor);

            if ($row === null) {
                break;
            }

            $shaped = LabTests::shape($row);
            $chain[] = [
                'id' => $shaped['id'],
                'revision' => $shaped['revision'],
                'title' => $shaped['title'],
                'digest' => $shaped['digest'],
                'createdAt' => $shaped['created_at'],
            ];
            $cursor = $shaped['supersedes_id'];
        }

        return $chain;
    }
}
