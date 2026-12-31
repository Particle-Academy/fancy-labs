<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use App\Lab\AgentFlo\AgentFloBriefs;
use App\Lab\Audio\AudioRunner;
use App\Lab\CatalogHttp\CatalogRunner as CatalogHttpRunner;
use App\Lab\CatalogPython\CatalogRunner;
use App\Lab\ChartMail\ChartMailRunner;
use App\Lab\ChatPython\ChatRunner;
use App\Lab\CodeEditor\CodeEditorRunner;
use App\Lab\Devtools\DevtoolsRunner;
use App\Lab\FeaturesPython\FeaturesRunner;
use App\Lab\FlowMcp\FlowMcpRunner;
use App\Lab\HashChain\HashChainRunner;
use App\Lab\Heuristics\CollectorRunner;
use App\Lab\Heuristics\HeuristicsRunner;
use App\Lab\NativeUi\NativeRunner;
use App\Lab\PdfReaderPython\PdfRunner;
use App\Lab\Pwa\PwaRunner;
use App\Lab\ScreensTemplate\ScreensTemplateRunner;
use App\Lab\Tests\LabTests;
use App\Lab\TradingCore\TradingCoreRunner;
use App\Lab\Tui\TuiRunner;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A test's lanes: the rows a person configures, and runs one at a time or as a queue.
 *
 * ## Why they are rows, and editable at any status
 *
 * Lanes used to be a runtime × model matrix frozen into the approved digest and
 * launched all at once. That made the only question "all of them?", when the
 * question a person actually has is "run this one again on node", "add a Haiku
 * lane", "queue these three". A lane is how a test is run, not what it asks, so
 * editing one never touches the gate: an approved test stays approved.
 *
 * ## Positions are the queue order
 *
 * `position` is 1..n with no gaps, rewritten whenever a lane is added, removed
 * or moved, because a queue started from these lanes runs them in this order and
 * a person reads the order off the page.
 */
final class TestLanes
{
    /** @return list<array<string,mixed>> */
    public function forTest(int $testId): array
    {
        $test = (new LabTests)->find($testId);

        return DB::table('lab_test_lanes')
            ->where('test_id', $testId)
            ->orderBy('position')
            ->get()
            ->map(static fn (object $l): array => self::shape($l, (string) $test['lab']))
            ->all();
    }

    /** @return array<string,mixed> */
    public function find(int $laneId): array
    {
        $lane = DB::table('lab_test_lanes')->find($laneId);

        if ($lane === null) {
            throw new RuntimeException("No such lane: {$laneId}");
        }

        $test = (new LabTests)->find((int) $lane->test_id);

        return self::shape($lane, (string) $test['lab']);
    }

    /**
     * @param  array<string,mixed>  $lane  `runtime`, `builder`, `model`, `reference`
     * @return array<string,mixed>
     */
    public function add(int $testId, array $lane): array
    {
        $test = $this->editable($testId);
        $lane = $this->normalised($lane);
        $this->assertValid($lane, $test);

        $position = (int) DB::table('lab_test_lanes')->where('test_id', $testId)->max('position') + 1;

        $id = DB::table('lab_test_lanes')->insertGetId(self::stored($lane) + [
            'test_id' => $testId,
            'position' => $position,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        (new LabTests)->returnIfNoLongerZeroPaid($testId);

        return $this->find($id);
    }

    /**
     * @param  array<string,mixed>  $changes
     * @return array<string,mixed>
     */
    public function update(int $laneId, array $changes): array
    {
        $current = $this->find($laneId);
        $test = $this->editable((int) $current['test_id']);

        $lane = $this->normalised(array_replace(
            ['runtime' => $current['runtime'], 'builder' => $current['builder'], 'model' => $current['model'], 'reference' => $current['reference'],
                'page_limit_usd' => $current['page_limit_usd']],
            array_intersect_key($changes, array_flip(['runtime', 'builder', 'model', 'reference', 'page_limit_usd'])),
        ));
        $this->assertValid($lane, $test);

        DB::table('lab_test_lanes')->where('id', $laneId)->update(self::stored($lane) + ['page_limit_usd' => null, 'updated_at' => now()]);
        (new LabTests)->returnIfNoLongerZeroPaid((int) $current['test_id']);

        return $this->find($laneId);
    }

    public function remove(int $laneId): void
    {
        $lane = $this->find($laneId);
        $this->editable((int) $lane['test_id']);

        DB::table('lab_test_lanes')->where('id', $laneId)->delete();
        $this->renumber((int) $lane['test_id']);
        // With no lanes left a run would add the model starter lane: not zero-paid.
        (new LabTests)->returnIfNoLongerZeroPaid((int) $lane['test_id']);
    }

    /** Move a lane to a 1-based position among its test's lanes. */
    public function move(int $laneId, int $position): void
    {
        $lane = $this->find($laneId);
        $testId = (int) $lane['test_id'];
        $this->editable($testId);

        $ids = DB::table('lab_test_lanes')->where('test_id', $testId)->orderBy('position')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id !== $laneId));
        $position = max(1, min($position, count($ids) + 1));
        array_splice($ids, $position - 1, 0, [$laneId]);

        foreach ($ids as $i => $id) {
            DB::table('lab_test_lanes')->where('id', $id)->update(['position' => $i + 1, 'updated_at' => now()]);
        }
    }

    /**
     * Replace a test's lanes wholesale, in the order given.
     *
     * @param  list<array<string,mixed>>  $lanes
     * @return list<array<string,mixed>>
     */
    public function replace(int $testId, array $lanes): array
    {
        $test = $this->editable($testId);

        if ($lanes === []) {
            throw new RuntimeException('A test needs at least one lane.');
        }

        $rows = [];
        foreach ($lanes as $i => $lane) {
            $lane = $this->normalised($lane);
            $errors = LaneCatalog::errors($lane, $test);

            if ($errors !== []) {
                throw new RuntimeException('Lane '.($i + 1).': '.implode(' ', $errors));
            }

            $rows[] = self::stored($lane);
        }

        DB::transaction(function () use ($testId, $rows): void {
            DB::table('lab_test_lanes')->where('test_id', $testId)->delete();

            foreach ($rows as $i => $lane) {
                DB::table('lab_test_lanes')->insert($lane + [
                    'test_id' => $testId,
                    'position' => $i + 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
        (new LabTests)->returnIfNoLongerZeroPaid($testId);

        return $this->forTest($testId);
    }

    /** Give a test its first lane, if it has none. */
    public function ensureStarter(int $testId): void
    {
        if (! DB::table('lab_test_lanes')->where('test_id', $testId)->exists()) {
            $test = (new LabTests)->find($testId);
            $starter = match ($test['kind'] ?? null) {
                ChartMailRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => ChartMailRunner::REFERENCE],
                HashChainRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => HashChainRunner::REFERENCE],
                AgentFloBriefs::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => AgentFloBriefs::REFERENCE],
                TradingCoreRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => TradingCoreRunner::REFERENCE],
                FlowMcpRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => FlowMcpRunner::REFERENCE],
                CatalogRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => CatalogRunner::REFERENCE],
                FeaturesRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => FeaturesRunner::REFERENCE],
                PdfRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => PdfRunner::REFERENCE],
                ChatRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => ChatRunner::REFERENCE],
                CatalogHttpRunner::PHP_KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => CatalogHttpRunner::REFERENCES[CatalogHttpRunner::PHP_KIND]],
                CatalogHttpRunner::NODE_KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => CatalogHttpRunner::REFERENCES[CatalogHttpRunner::NODE_KIND]],
                TuiRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => TuiRunner::REFERENCE],
                AudioRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => AudioRunner::REFERENCE],
                PwaRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => PwaRunner::REFERENCE],
                ScreensTemplateRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => ScreensTemplateRunner::REFERENCE],
                CodeEditorRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => CodeEditorRunner::REFERENCE],
                DevtoolsRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => DevtoolsRunner::REFERENCE],
                NativeRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => NativeRunner::REFERENCE],
                CollectorRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => CollectorRunner::REFERENCE],
                HeuristicsRunner::KIND => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => HeuristicsRunner::REFERENCE],
                'terminal-host', 'terminal-pty' => ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => $test['kind'].'-v1'],
                default => LaneCatalog::starter(),
            };
            $this->add($testId, $starter);
        }
    }

    /**
     * A revision keeps its predecessor's lanes. They belong to the test, not to
     * one wording of it; a person who set up four lanes should not find one.
     */
    public function carryTo(int $fromTestId, int $toTestId): void
    {
        DB::table('lab_test_lanes')->where('test_id', $fromTestId)->update(['test_id' => $toTestId, 'updated_at' => now()]);
    }

    /** @return array<string,mixed> */
    public static function shape(object $l, string $lab): array
    {
        $lane = [
            'id' => (int) $l->id,
            'test_id' => (int) $l->test_id,
            'position' => (int) $l->position,
            'runtime' => (string) $l->runtime,
            'builder' => (string) $l->builder,
            'model' => $l->model === null ? null : (string) $l->model,
            'reference' => $l->reference === null ? null : (string) $l->reference,
            'page_limit_usd' => LaneCatalog::pageLimit($l->page_limit_usd ?? null),
        ];

        return $lane + ['label' => LaneCatalog::label($lane, $lab)];
    }

    /** @return array<string,mixed> the test, if its lanes may be edited */
    private function editable(int $testId): array
    {
        $test = (new LabTests)->find($testId);

        // A superseded revision's lanes moved to its successor. Editing the old
        // one would change nothing anyone can run.
        if ($test['status'] === LabTests::STATUS_SUPERSEDED) {
            throw new RuntimeException("Test #{$testId} is superseded; edit the lanes on its latest revision.");
        }

        return $test;
    }

    /**
     * @param  array<string,mixed>  $lane
     * @return array{runtime:string, builder:string, model:?string, reference:?string}
     */
    private function normalised(array $lane): array
    {
        $builder = (string) ($lane['builder'] ?? LaneCatalog::BUILDER_MODEL);

        return [
            'runtime' => (string) ($lane['runtime'] ?? ''),
            'builder' => $builder,
            // One or the other, never both: a stale model on a control lane is
            // a label that lies about what built the artifact.
            'model' => $builder === LaneCatalog::BUILDER_MODEL ? (string) ($lane['model'] ?? '') : null,
            'reference' => $builder === LaneCatalog::BUILDER_REFERENCE ? (string) ($lane['reference'] ?? '') : null,
            // Raw until validated (LaneCatalog::errors refuses a bad one); stored() casts.
            'page_limit_usd' => ($lane['page_limit_usd'] ?? null) === '' ? null : ($lane['page_limit_usd'] ?? null),
        ];
    }

    /**
     * A validated lane as its row. No override = no column written, so the data
     * migrations that add lanes before the column existed still run.
     */
    private static function stored(array $lane): array
    {
        $limit = LaneCatalog::pageLimit($lane['page_limit_usd'] ?? null);
        unset($lane['page_limit_usd']);

        return $limit === null ? $lane : $lane + ['page_limit_usd' => $limit];
    }

    /**
     * @param  array<string,mixed>  $lane
     * @param  array<string,mixed>  $test
     */
    private function assertValid(array $lane, array $test): void
    {
        $errors = LaneCatalog::errors($lane, $test);

        if ($errors !== []) {
            throw new RuntimeException('Lane refused: '.implode(' ', $errors));
        }
    }

    private function renumber(int $testId): void
    {
        $ids = DB::table('lab_test_lanes')->where('test_id', $testId)->orderBy('position')->orderBy('id')->pluck('id');

        foreach ($ids as $i => $id) {
            DB::table('lab_test_lanes')->where('id', $id)->update(['position' => $i + 1]);
        }
    }
}
