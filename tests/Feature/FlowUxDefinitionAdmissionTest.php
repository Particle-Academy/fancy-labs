<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\FlowUx\FlowUxControl;
use App\Lab\FlowUx\FlowUxReference;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class FlowUxDefinitionAdmissionTest extends TestCase
{
    use RefreshDatabase;

    private const REVIEWED_DIGEST = '204cc90f853d48ac0e127e619f5bfc366c5aacf61a403f55ce1fda897eb98b7d';

    private function definition(array $changes = []): TestSpec
    {
        return LabTests::specOf(array_replace(require database_path('data/flow_ux_control.php'), $changes));
    }

    private function lane(): array
    {
        return ['runtime' => 'node', 'builder' => 'reference', 'model' => null, 'reference' => FlowUxReference::NAME];
    }

    /** Owned database fixture, including deliberate corruption for refusal tests. */
    private function stored(?int $id = null, array $changes = [], string $status = 'approved'): array
    {
        $spec = $this->definition($changes);
        $store = new LabTests;
        $id ??= $store->draft($spec, 'definition386-fixture')['id'];
        $values = array_map(static fn ($value) => is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value, $spec->canonical());
        $values['input'] = $spec->input === [] ? null : json_encode($spec->input, JSON_THROW_ON_ERROR);
        DB::table('lab_tests')->where('id', $id)->update($values + ['digest' => $spec->digest(), 'status' => $status]);

        return $store->find($id);
    }

    private function admissionState(): array
    {
        return array_map(static fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(static fn ($row): array => (array) $row)->all(),
            ['lab_runs', 'lab_lanes', 'spend_ledger', 'lab_test_approvals']);
    }

    private function refuseBeforeQueue(int $id, ?array $lane = null, string $policy = 'checks', ?string $reason = null): void
    {
        Queue::fake();
        // Availability is not what these admission tests measure.
        Cache::put('flabs:lanes:executors:flow:node', '', 60);
        Cache::put('flabs:lanes:executors:kinds:node', $this->definition()->mustUseKinds, 60);
        $before = $this->admissionState();
        $refused = false;
        try {
            (new LabRuns)->queueConfigurations($id, [$lane ?? $this->lane()], reviewPolicy: $policy);
        } catch (RuntimeException $error) {
            $refused = true;
            if ($reason !== null) {
                $this->assertStringContainsString($reason, strtolower($error->getMessage()));
            }
        }
        $this->assertTrue($refused, 'The public API must refuse before allocating a run.');
        $this->assertSame($before, $this->admissionState(), 'Admission refusal must not alter history, approvals or spend.');
        Queue::assertNothingPushed();
    }

    public function test_the_committed_frozen_spec_recomputes_to_the_explicit_reviewed_digest(): void
    {
        $this->assertSame(self::REVIEWED_DIGEST, $this->definition()->digest(), 'Canonical/spec drift needs an explicit new review.');
    }

    public function test_the_exact_approved_definition_is_eligible_at_a_different_local_id(): void
    {
        $row = $this->stored();
        $this->assertNotSame(7, $row['id']);
        $this->assertSame(self::REVIEWED_DIGEST, $row['digest']);
        $this->assertTrue(FlowUxReference::accepts($row, $this->lane()));
    }

    public function test_the_normal_draft_request_and_agent_approval_path_can_queue_the_frozen_words(): void
    {
        Queue::fake();
        $store = new LabTests;
        $draft = $store->draft($this->definition(), 'definition386-rehearsal');
        $this->assertNotSame(7, $draft['id']);
        $this->assertFalse(FlowUxReference::accepts($draft, $this->lane()), 'An unapproved draft cannot execute.');
        (new TestLanes)->replace($draft['id'], [$this->lane()]);
        $this->assertTrue($store->isZeroPaid($draft['id']), 'Configuration/approval matching must not require an already approved row.');
        $store->requestApproval($draft['id']);
        $approved = $store->approveAsAgent($draft['id'], 'definition386-rehearsal', 'Exact reviewed frozen spec; isolated zero-paid reference.');
        $this->assertSame('approved', $approved['status']);
        $this->assertTrue(FlowUxReference::accepts($approved, $this->lane()));
        Cache::put('flabs:lanes:executors:flow:node', '', 60);
        Cache::put('flabs:lanes:executors:kinds:node', $this->definition()->mustUseKinds, 60);
        $run = (new LabRuns)->queueConfigurations($draft['id'], [$this->lane()], reviewPolicy: 'checks');
        $this->assertSame($draft['id'], $run['test_id']);
        $this->assertSame(self::REVIEWED_DIGEST, $run['digest']);
        $this->assertSame('checks', $run['review_policy']);
        Queue::assertPushed(RunLaneJob::class, 1);
        $this->assertSame(0, DB::table('spend_ledger')->count());
    }

    public static function changedWords(): array
    {
        return [
            'title' => [['title' => 'Different approved title']],
            'brief' => [['brief' => 'Different approved brief']],
            'structural' => [['structural' => 'Different structural requirement']],
            'semantic' => [['semantic' => 'Different semantic requirement']],
            'input' => [['input' => ['customers' => 'different']]],
            'required kinds' => [['must_use_kinds' => ['manual_trigger']]],
            'pause' => [['expects_pause' => true]],
            'reference images' => [['reference_ids' => [123]]],
            'kind' => [['kind' => 'workbook']],
        ];
    }

    #[DataProvider('changedWords')]
    public function test_an_unrelated_definition_at_id_seven_refuses_even_with_a_valid_new_digest(array $change): void
    {
        $row = $this->stored(7, $change);
        $this->assertSame($this->definition($change)->digest(), $row['digest']);
        $this->assertFalse(FlowUxReference::accepts($row, $this->lane()));
        $this->refuseBeforeQueue($row['id']);
    }

    public static function unapproved(): array
    {
        return [['draft'], ['awaiting_approval'], ['superseded']];
    }

    #[DataProvider('unapproved')]
    public function test_unapproved_or_superseded_words_never_grant_execution(string $status): void
    {
        $row = $this->stored(7, status: $status);
        $this->assertFalse(FlowUxReference::accepts($row, $this->lane()));
        $this->refuseBeforeQueue($row['id']);
    }

    public function test_a_forged_stored_digest_and_missing_words_refuse(): void
    {
        $row = $this->stored(7);
        $forged = array_replace($row, ['digest' => str_repeat('f', 64)]);
        $this->assertFalse(FlowUxReference::accepts($forged, $this->lane()));
        unset($row['brief']);
        $this->assertFalse(FlowUxReference::accepts($row, $this->lane()));
    }

    public function test_a_captured_row_cannot_outlive_tampering_or_supersession_in_the_store(): void
    {
        $row = $this->stored(7);
        DB::table('lab_tests')->where('id', 7)->update(['brief' => 'Changed behind the captured approved object']);
        $this->assertFalse(FlowUxReference::accepts($row, $this->lane()));
        $row = $this->stored(7);
        DB::table('lab_tests')->where('id', 7)->update(['status' => 'superseded']);
        $this->assertFalse(FlowUxReference::accepts($row, $this->lane()));
    }

    public function test_two_approved_copies_with_the_same_digest_refuse_instead_of_splitting_credit(): void
    {
        $one = $this->stored(7);
        $two = $this->stored();
        $this->assertSame($one['digest'], $two['digest']);
        $this->assertFalse(FlowUxReference::accepts($one, $this->lane()));
        $this->assertFalse(FlowUxReference::accepts($two, $this->lane()));
        $this->refuseBeforeQueue($one['id'], reason: 'duplicate');
        $this->refuseBeforeQueue($two['id'], reason: 'duplicate');
    }

    public function test_a_slug_does_not_turn_other_words_into_the_control(): void
    {
        $row = $this->stored(7, ['title' => 'Only the slug resembles a batch test']);
        DB::table('lab_tests')->where('id', $row['id'])->update(['slug' => 'flow-ux-control-v1']);
        $this->assertFalse(FlowUxReference::accepts((new LabTests)->find($row['id']), $this->lane()));
    }

    public function test_cached_capability_cannot_outlive_tampering_or_a_duplicate_approved_copy(): void
    {
        $row = $this->stored(7);
        $reader = new CoverageApplicability;
        $this->assertTrue($reader->assess('fancy-auto-common', $row, [$this->lane()])['can_load']);
        DB::table('lab_tests')->where('id', 7)->update(['brief' => 'Tampered behind the cached capability']);
        $this->assertFalse($reader->assess('fancy-auto-common', $row, [$this->lane()])['can_load']);

        $row = $this->stored(7);
        $reader = new CoverageApplicability;
        $this->assertTrue($reader->assess('fancy-auto-common', $row, [$this->lane()])['can_load']);
        $this->stored();
        $this->assertFalse($reader->assess('fancy-auto-common', $row, [$this->lane()])['can_load']);
    }

    public function test_a_draft_copy_does_not_make_the_single_approved_definition_ambiguous(): void
    {
        $one = $this->stored(7);
        $this->stored(status: 'draft');
        $this->assertTrue(FlowUxReference::accepts($one, $this->lane()));
    }

    public function test_the_control_checks_definition_before_reading_any_candidate_registry(): void
    {
        $row = $this->stored(7, ['title' => 'Different words at the old numeric slot']);
        $directory = storage_path('framework/testing/definition386-registry-'.bin2hex(random_bytes(6)));
        $this->assertTrue(mkdir($directory));
        $this->assertTrue(mkdir($directory.'/candidates.json'));
        config(['lab.kit_site.root' => $directory]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exact reviewed approved definition');
        try {
            (new FlowUxControl)->run(LabTest::fromRow($row));
        } finally {
            $this->assertTrue(rmdir($directory.'/candidates.json'));
            $this->assertTrue(rmdir($directory));
        }
    }

    public function test_a_duplicate_appearing_after_preflight_is_refused_in_the_admission_transaction(): void
    {
        $row = $this->stored(7);
        $outerLevel = DB::transactionLevel();
        $inserted = false;
        DB::listen(function ($event) use (&$inserted, $outerLevel): void {
            if (! $inserted && DB::transactionLevel() > $outerLevel
                && str_starts_with(strtolower($event->sql), 'select') && str_contains($event->sql, 'lab_tests')) {
                $inserted = true;
                $this->stored();
            }
        });
        $this->refuseBeforeQueue($row['id'], reason: 'duplicate');
        $this->assertTrue($inserted, 'The control must change approval after preflight, inside admission.');
    }

    public function test_a_queued_worker_refuses_a_later_duplicate_before_the_control_can_run(): void
    {
        $row = $this->stored(7);
        Queue::fake();
        Cache::put('flabs:lanes:executors:flow:node', '', 60);
        Cache::put('flabs:lanes:executors:kinds:node', $this->definition()->mustUseKinds, 60);
        $run = (new LabRuns)->queueConfigurations($row['id'], [$this->lane()], reviewPolicy: 'checks');
        $laneId = (int) DB::table('lab_lanes')->where('run_id', $run['id'])->value('id');
        $this->stored();
        $calls = 0;
        $this->mock(FlowUxControl::class, function ($mock) use (&$calls): void {
            $mock->shouldReceive('run')->andReturnUsing(function () use (&$calls): array {
                $calls++;

                return ['clean' => true, 'report' => ['structural' => ['outcome' => 'pass', 'reasoning' => 'fake control', 'evidence' => []],
                    'semantic' => ['outcome' => 'unknown', 'reasoning' => 'reference', 'evidence' => []]], 'engine' => ['used_packages' => []]];
            });
        });
        $refused = false;
        try {
            (new RunLaneJob($laneId))->handle();
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Duplicate approved', $error->getMessage());
            $refused = true;
        }
        $this->assertTrue($refused);
        $this->assertSame(0, $calls, 'No fixture or native control may execute after approval becomes ambiguous.');
        $saved = DB::table('lab_lanes')->find($laneId);
        $this->assertSame('failed', $saved->status);
        $this->assertSame([], json_decode($saved->used ?? '[]', true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_the_approved_definition_still_requires_the_exact_lane_and_checks_policy(): void
    {
        $row = $this->stored(7);
        foreach ([['runtime' => 'php'], ['runtime' => 'python'], ['runtime' => 'rust'], ['builder' => 'model'],
            ['reference' => 'graph'], ['model' => 'claude-haiku-5-5']] as $change) {
            $this->assertFalse(FlowUxReference::accepts($row, array_replace($this->lane(), $change)));
        }
        $this->refuseBeforeQueue($row['id'], policy: 'model', reason: 'checks-only');
    }
}
