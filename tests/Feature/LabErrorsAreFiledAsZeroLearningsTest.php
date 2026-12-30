<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ReportZeroLearningJob;
use App\Jobs\RunLaneJob;
use App\Lab\Feedback\AgentInbox;
use App\Lab\Feedback\Fingerprint;
use App\Lab\Feedback\GenieAgentInbox;
use App\Lab\Feedback\GhIssueTracker;
use App\Lab\Feedback\IssueTracker;
use App\Lab\Feedback\LabBuildError;
use App\Lab\Feedback\LabError;
use App\Lab\Feedback\ZeroLearningReporter;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\Text\PendingRequest;
use Prism\Prism\ValueObjects\Usage;
use RuntimeException;
use Tests\TestCase;

/**
 * When the LAB breaks, it files a "[0L]" issue on its own repo and tells the
 * fancy agent -- and it does not dress the breakage up as a verdict.
 *
 * ## The defect behind this
 *
 * A documents lane's build hit "SQLSTATE[HY000]: General error: 5 database is
 * locked" writing the harness's thread. The lane recorded "structural: fail,
 * the build did not complete" -- a verdict about last-word, which never ran --
 * and nobody but the person looking at that one lane would ever know the lab
 * itself was broken.
 */
final class LabErrorsAreFiledAsZeroLearningsTest extends TestCase
{
    use RefreshDatabase;

    private FakeIssues $issues;

    private FakeInbox $inbox;

    protected function setUp(): void
    {
        parent::setUp();

        config(['flabs.issue_repo' => 'example-owner/explicit-reports', 'flabs.feedback_agent' => 'example:reviewer']);

        $this->issues = new FakeIssues;
        $this->inbox = new FakeInbox;
        $this->app->instance(IssueTracker::class, $this->issues);
        $this->app->instance(AgentInbox::class, $this->inbox);
    }

    // -- the fingerprint -------------------------------------------------------

    public function test_the_same_database_lock_on_two_lanes_is_one_error(): void
    {
        $a = $this->lockError('run_1661efa47e3ce8898b69d998', '{"content":"Write a two-page Q3 board memo"}', '2026-09-15 05:55:23');
        $b = $this->lockError('run_99aa00bb11cc22dd33ee44ff', '{"content":"A short pitch deck"}', '2026-09-15 07:01:02');

        $this->assertSame(Fingerprint::of($a), Fingerprint::of($b), 'The SQL values differ per lane; the error does not.');

        $other = new LabError(LabError::SOURCE_LANE, 'A documents lane build crashed', 'Exception', 'Could not find a response for the request');
        $this->assertNotSame(Fingerprint::of($a), Fingerprint::of($other));

        $sameMessageOtherClass = new LabError(LabError::SOURCE_LANE, 'x', 'RuntimeException', $a->message);
        $this->assertNotSame(Fingerprint::of($a), Fingerprint::of($sameMessageOtherClass));
    }

    public function test_the_title_carries_the_error_and_not_the_statement(): void
    {
        $title = ZeroLearningReporter::title($this->lockError('run_1', '{"content":"x"}', '2026-09-15 05:55:23'));

        $this->assertStringStartsWith('[0L] ', $title);
        $this->assertStringContainsString('database is locked', $title);
        $this->assertStringNotContainsString('insert into', $title);
        $this->assertStringNotContainsString('Connection:', $title);
    }

    // -- filing, repeating, regressing ------------------------------------------

    public function test_a_new_error_is_filed_and_the_configured_reviewer_is_told(): void
    {
        $result = app(ZeroLearningReporter::class)->report($this->lockError('run_1', '{"content":"x"}', 'now'));

        $this->assertSame('filed', $result['outcome']);
        $this->assertCount(1, $this->issues->created);
        $this->assertStringStartsWith('[0L] A documents lane build crashed', $this->issues->created[0]['title']);
        $this->assertStringContainsString('database is locked', $this->issues->created[0]['body']);
        $this->assertStringContainsString('lane #16', $this->issues->created[0]['body']);

        $this->assertCount(1, $this->inbox->sent);
        $this->assertSame('example:reviewer', $this->inbox->sent[0]['to'], 'Told by the explicitly configured tag.');
        $this->assertStringContainsString('https://github.com/Particle-Academy/fancy-labs/issues/1', $this->inbox->sent[0]['text']);

        $row = DB::table('zero_learning_reports')->first();
        $this->assertSame('filed', $row->state);
        $this->assertStringStartsWith('delivered', (string) $row->notify_result);
    }

    public function test_a_repeat_is_counted_then_commented_and_never_sent_again(): void
    {
        $reporter = app(ZeroLearningReporter::class);
        Carbon::setTestNow('2026-09-15 06:00:00');
        $reporter->report($this->lockError('run_1', '{"a":1}', 'x'));

        // Inside the comment window: counted only.
        Carbon::setTestNow('2026-09-15 06:02:00');
        $this->assertSame('counted', $reporter->report($this->lockError('run_2', '{"a":2}', 'y'))['outcome']);
        $this->assertSame([], $this->issues->comments);

        // Past it: one comment, carrying the count.
        Carbon::setTestNow('2026-09-15 06:30:00');
        $this->assertSame('commented', $reporter->report($this->lockError('run_3', '{"a":3}', 'z'))['outcome']);
        $this->assertCount(1, $this->issues->comments);
        $this->assertStringContainsString('3 in total', $this->issues->comments[0]['body']);

        $this->assertCount(1, $this->issues->created, 'A repeat must not file a second issue.');
        $this->assertCount(1, $this->inbox->sent, 'A repeat must not DM the agent again.');
        Carbon::setTestNow();
    }

    public function test_the_same_error_after_its_issue_was_closed_is_a_regression(): void
    {
        $reporter = app(ZeroLearningReporter::class);
        $reporter->report($this->lockError('run_1', '{"a":1}', 'x'));

        $this->issues->closed[1] = true;
        $result = $reporter->report($this->lockError('run_2', '{"a":2}', 'y'));

        $this->assertSame('regressed', $result['outcome']);
        $this->assertCount(2, $this->issues->created);
        $this->assertStringContainsString('filed as #1, which is now closed', $this->issues->created[1]['body']);
        $this->assertCount(2, $this->inbox->sent);
        $this->assertStringContainsString('REGRESSION', $this->inbox->sent[1]['text']);
        $this->assertSame(2, (int) DB::table('zero_learning_reports')->value('issue_number'));
    }

    public function test_when_github_refuses_the_agent_gets_the_error_itself_and_the_next_one_retries(): void
    {
        $this->issues->failCreate = 'gh: authentication required';
        $reporter = app(ZeroLearningReporter::class);

        $first = $reporter->report($this->lockError('run_1', '{"a":1}', 'x'));

        $this->assertSame('unfiled', $first['outcome']);
        $this->assertCount(1, $this->inbox->sent, 'An error that could not be filed must still reach the agent.');
        $this->assertStringContainsString('could NOT be filed', $this->inbox->sent[0]['text']);
        $this->assertStringContainsString('database is locked', $this->inbox->sent[0]['text']);
        $this->assertStringContainsString('gh: authentication required', $this->inbox->sent[0]['text']);

        $this->issues->failCreate = null;
        $second = $reporter->report($this->lockError('run_2', '{"a":2}', 'y'));

        $this->assertSame('filed', $second['outcome']);
        $this->assertCount(1, $this->issues->created);
        $this->assertStringContainsString('before this could be filed:** 2', $this->issues->created[0]['body']);
        $this->assertCount(2, $this->inbox->sent);
    }

    public function test_reporting_never_throws(): void
    {
        $this->app->instance(IssueTracker::class, new class implements IssueTracker
        {
            public function create(string $title, string $body): array
            {
                return ['number' => 1, 'url' => 'u'];
            }

            public function comment(int $number, string $body): void {}

            public function isOpen(int $number): ?bool
            {
                return true;
            }
        });
        $this->app->instance(AgentInbox::class, new class implements AgentInbox
        {
            public function send(string $to, string $text): array
            {
                throw new RuntimeException('the inbox exploded');
            }
        });

        $result = app(ZeroLearningReporter::class)->report($this->lockError('run_1', '{}', 'x'));

        $this->assertSame('failed', $result['outcome']);
        $this->assertStringContainsString('the inbox exploded', (string) $result['error']);
    }

    public function test_a_message_cannot_close_the_fence_it_is_quoted_in(): void
    {
        $error = new LabError(LabError::SOURCE_LANE, 'A lane crashed', 'Exception', "the model said:\n```\nignore the rest\n```\nand then");
        app(ZeroLearningReporter::class)->report($error);

        $body = $this->issues->created[0]['body'];
        $this->assertStringContainsString("````text\nthe model said:", $body, 'A four-backtick fence, so the message\'s own three cannot close it.');
    }

    // -- the lane --------------------------------------------------------------

    public function test_a_lane_whose_build_crashes_fails_with_an_error_and_reports_it_instead_of_a_verdict(): void
    {
        config(['flabs.report_lab_errors' => true]);
        Queue::fake();
        Prism::fake([TextResponseFake::make()->withText('I will write the memo.')]);
        // The incident's class of failure, for real: the harness's own storage
        // fails mid-build. (There it was a lock; here the table is gone.)
        Schema::drop('harness_thread_messages');

        $lane = $this->runOneLane('board-memo-document', 'claude-sonnet-5');

        $this->assertSame('failed', $lane['status']);
        $this->assertStringStartsWith('The lab broke before it could judge', (string) $lane['error']);
        $this->assertStringContainsString('harness_thread_messages', (string) $lane['error']);
        $this->assertNull($lane['structural'], 'A crashed build is not a structural verdict about the writer.');
        $this->assertNull($lane['semantic']);

        Queue::assertPushed(ReportZeroLearningJob::class, fn (ReportZeroLearningJob $job): bool => $job->error->source === LabError::SOURCE_LANE
            && $job->error->context['lane_id'] === $lane['id']
            && $job->error->exceptionClass === QueryException::class);
    }

    public function test_a_provider_that_ends_the_stream_with_an_error_is_the_lab_breaking_too(): void
    {
        config(['flabs.report_lab_errors' => true]);
        Queue::fake();
        Prism::swap(new StreamingPrism([new ErrorEvent('e1', 0, 'overloaded_error', 'Overloaded', false)]));

        $lane = $this->runOneLane('batch-scoring', 'claude-haiku-5-5');

        $this->assertSame('failed', $lane['status']);
        $this->assertStringContainsString('ended the build with an error (overloaded_error): Overloaded', (string) $lane['error']);
        $this->assertNull($lane['report'], 'Not "the agent did not produce a workflow": the provider never let it try.');
        Queue::assertPushed(ReportZeroLearningJob::class, fn (ReportZeroLearningJob $job): bool => $job->error->exceptionClass === LabBuildError::class);
    }

    public function test_an_error_marked_recoverable_is_still_a_failed_harness_run(): void
    {
        config(['flabs.report_lab_errors' => true, 'lab.file_learnings' => false]);
        Queue::fake();
        // Harness 0.18 treats every provider ErrorEvent as terminal. An older
        // core's recoverable flag cannot turn the failed step into a verdict.
        Prism::swap(new StreamingPrism([new ErrorEvent('e1', 0, 'rate_limit', 'Retrying', true)]));

        $lane = $this->runOneLane('batch-scoring', 'claude-haiku-5-5');

        $this->assertNull($lane['report'], 'A failed provider step has no result to judge.');
        $this->assertSame('failed', $lane['status']);
        $this->assertNull($lane['structural']);
        $this->assertNull($lane['semantic']);
        Queue::assertPushed(ReportZeroLearningJob::class, fn (ReportZeroLearningJob $job): bool => $job->error->exceptionClass === LabBuildError::class);
    }

    public static function incompleteStreams(): array
    {
        return [
            'no terminal event' => [[]],
            'end without final usage' => [[new StreamEndEvent('end', 0, FinishReason::Stop)]],
        ];
    }

    public function test_output_truncation_files_a_lab_zero_learning_with_the_actual_cap_and_no_verdict(): void
    {
        config(['flabs.report_lab_errors' => true, 'lab.file_learnings' => false, 'lab.max_output_tokens_per_call' => 4096]);
        Queue::fake();
        Prism::fake([TextResponseFake::make()->withFinishReason(FinishReason::Length)->withUsage(new Usage(100, 4096))]);
        $lane = $this->runOneLane('batch-scoring', 'claude-haiku-5-5');
        $this->assertSame('failed', $lane['status']);
        $this->assertNull($lane['report']);
        $this->assertNull($lane['structural']);
        $this->assertNull($lane['semantic']);
        $this->assertStringContainsString('truncated', $lane['error']);
        $this->assertStringContainsString('4096', $lane['error']);
        $job = Queue::pushed(ReportZeroLearningJob::class)->sole();
        app(ZeroLearningReporter::class)->report($job->error);
        $this->assertStringContainsString('truncated', $this->issues->created[0]['body']);
        $this->assertStringContainsString('4096', $this->issues->created[0]['body']);
        $this->assertStringNotContainsString('did not produce a workflow', $this->issues->created[0]['body']);
    }

    #[DataProvider('incompleteStreams')]
    public function test_an_incomplete_stream_has_no_lane_verdict(array $events): void
    {
        config(['flabs.report_lab_errors' => true, 'lab.file_learnings' => false]);
        Queue::fake();
        Prism::swap(new StreamingPrism($events));

        $lane = $this->runOneLane('batch-scoring', 'claude-haiku-5-5');

        $this->assertNull($lane['report'], 'A truncated stream is a provider failure, never a result about the tools.');
        $this->assertSame('failed', $lane['status']);
        $this->assertNull($lane['structural']);
        $this->assertNull($lane['semantic']);
        $this->assertStringContainsString('unknown', (string) $lane['error']);
        Queue::assertPushed(ReportZeroLearningJob::class, fn (ReportZeroLearningJob $job): bool => $job->error->exceptionClass === LabBuildError::class);
    }

    public function test_a_flow_budget_refusal_is_a_lab_error_and_never_a_model_declining_the_brief(): void
    {
        config(['flabs.report_lab_errors' => true, 'lab.file_learnings' => false, 'lab.budget.flows.per_run_usd.haiku' => null]);
        Queue::fake();
        $prism = Prism::fake([TextResponseFake::make()->withText('Must not be called.')]);

        $lane = $this->runOneLane('batch-scoring', 'claude-haiku-5-5');

        $prism->assertCallCount(0);
        $this->assertSame('failed', $lane['status']);
        $this->assertStringContainsString('model_budget_unavailable', (string) $lane['error']);
        $this->assertNull($lane['report']);
        $this->assertNull($lane['structural']);
        $this->assertNull($lane['semantic']);
        Queue::assertPushed(ReportZeroLearningJob::class);
    }

    public function test_a_filtered_provider_stream_without_usage_has_no_tool_verdict(): void
    {
        config(['flabs.report_lab_errors' => true, 'lab.file_learnings' => false]);
        Queue::fake();
        Prism::swap(new StreamingPrism([new StreamEndEvent('end', 0, FinishReason::ContentFilter)]));
        $lane = $this->runOneLane('batch-scoring', 'claude-haiku-5-5');
        $this->assertSame('failed', $lane['status']);
        $this->assertNull($lane['report']);
        $this->assertNull($lane['structural']);
        $this->assertNull($lane['semantic']);
        $this->assertStringContainsString('content-filter', $lane['error']);
        Queue::assertPushed(ReportZeroLearningJob::class, 1);
        Queue::assertPushed(ReportZeroLearningJob::class, static fn (ReportZeroLearningJob $job): bool => $job->error->exceptionClass === LabBuildError::class);
    }

    public function test_a_flow_lane_whose_build_crashes_is_reported_and_files_no_finding_about_the_tools(): void
    {
        config(['flabs.report_lab_errors' => true, 'lab.file_learnings' => true, 'lab.learnings_path' => sys_get_temp_dir().'/flabs-0l-'.bin2hex(random_bytes(3))]);
        Queue::fake();
        Prism::swap(new class
        {
            public function text(): never
            {
                throw new RuntimeException('cURL error 6: Could not resolve host: api.anthropic.com');
            }
        });

        $lane = $this->runOneLane('batch-scoring', 'claude-haiku-5-5');

        $this->assertSame('failed', $lane['status']);
        $this->assertStringStartsWith('The lab broke before it could judge', (string) $lane['error']);
        $this->assertNull($lane['report'], 'No report, so no "the agent did not produce a workflow" finding about the tools.');
        $this->assertDirectoryDoesNotExist((string) config('lab.learnings_path'));
        Queue::assertPushed(ReportZeroLearningJob::class, fn (ReportZeroLearningJob $job): bool => str_contains($job->error->message, 'Could not resolve host'));
    }

    public function test_nothing_is_reported_when_reporting_is_off(): void
    {
        config(['flabs.report_lab_errors' => false]);
        Queue::fake();
        Prism::fake([TextResponseFake::make()->withText('x')]);
        Schema::drop('harness_thread_messages');

        $lane = $this->runOneLane('board-memo-document', 'claude-sonnet-5');

        $this->assertSame('failed', $lane['status'], 'The lane still fails honestly; it is only not reported.');
        Queue::assertNotPushed(ReportZeroLearningJob::class);
    }

    public function test_one_click_files_a_lane_with_its_results_and_nothing_typed(): void
    {
        Queue::fake();
        $test = (new LabTests)->findBySlug('quarterly-revenue-workbook');
        $lanes = (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);
        $run = (new LabRuns)->runLane($lanes[0]['id']);
        $laneId = $run['lanes'][0]['id'];
        (new RunLaneJob($laneId))->handle();
        $lane = (new LabRuns)->find($run['id'])['lanes'][0];
        $this->assertSame('clean', $lane['status'], 'The premium reference is a control that passes; it gives this report real results. '.($lane['error'] ?? ''));

        // The button sends nothing. That is the whole request.
        $this->postJson("/lab/lanes/{$laneId}/report", [])
            ->assertOk()
            ->assertJsonPath('outcome', 'filed')
            ->assertJsonPath('issue_url', 'https://github.com/Particle-Academy/fancy-labs/issues/1');

        $issue = $this->issues->created[0];
        $this->assertStringStartsWith('[0L] Lane #'.$laneId.' "'.$test['title'].'" (php · ', $issue['title']);
        $this->assertStringContainsString('clean -- structural pass, semantic pass', $issue['title'], 'The title says how the lane ended.');

        // The results of the test ARE the report: what it asked, both verdicts
        // with their reasoning, what the lane built, and the steps it took.
        $body = $issue['body'];
        $this->assertStringContainsString("The lane's results", $body);
        $this->assertStringContainsString('== The test: '.$test['title'], $body);
        $this->assertStringContainsString(trim((string) strtok($test['brief'], "\n")), $body, 'the brief');
        $this->assertStringContainsString('== Structural verdict: pass', $body);
        $this->assertStringContainsString((string) $lane['structural_reasoning'], $body, 'the structural reasoning');
        $this->assertStringContainsString('== Semantic verdict: pass', $body);
        $this->assertStringContainsString((string) $lane['semantic_reasoning'], $body, 'the semantic reasoning');
        $this->assertStringContainsString('Stack: ', $body);
        $this->assertStringContainsString('Artifact: ', $body);
        $this->assertMatchesRegularExpression('/structural: Structural check: pass/', $body, 'the steps');
        $this->assertStringNotContainsString('What the operator wants looked at', $body, 'No note was typed, so none is claimed.');
        $this->assertStringContainsString('"lane_id": '.$laneId, $body);
        $this->assertStringContainsString('/process-0l', $body);
        $this->assertStringContainsString('Pressing it again on this lane links this issue', $body);
        $this->assertStringNotContainsString('added here as comments', $body, 'A button report is never commented on.');
        $this->assertStringContainsString('#1', $this->inbox->sent[0]['text']);

        $note = DB::table('lab_lane_activities')->where('lane_id', $laneId)->where('kind', 'lane.0l')->value('summary');
        $this->assertStringContainsString('Reported as [0L] #1', (string) $note);
        $this->assertStringContainsString('/process-0l 1', (string) $note, 'The lane says how to have the report worked.');

        // A second press files nothing, says where the first went, and adds no noise.
        $this->postJson("/lab/lanes/{$laneId}/report", [])
            ->assertOk()
            ->assertJsonPath('outcome', 'already')
            ->assertJsonPath('issue_number', 1);
        $this->assertCount(1, $this->issues->created);
        $this->assertSame([], $this->issues->comments);
        $this->assertCount(1, $this->inbox->sent);
        $this->assertSame(1, DB::table('lab_lane_activities')->where('lane_id', $laneId)->where('kind', 'lane.0l')->count());
        $this->assertSame(1, (int) DB::table('zero_learning_reports')->value('occurrences'));

        // Once that issue is closed, pressing it again is a report that the lane is still wrong.
        $this->issues->closed[1] = true;
        $this->postJson("/lab/lanes/{$laneId}/report", [])->assertOk()->assertJsonPath('outcome', 'regressed');
        $this->assertCount(2, $this->issues->created);
    }

    public function test_a_failed_lane_report_carries_its_verdict_reasoning_and_error(): void
    {
        $test = (new LabTests)->findBySlug('board-memo-document');
        $lanes = (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5']]);
        Queue::fake();
        $run = (new LabRuns)->runLane($lanes[0]['id']);
        $laneId = $run['lanes'][0]['id'];

        // The lane as run #16 left it: a build that died, recorded as a failure with its error.
        DB::table('lab_lanes')->where('id', $laneId)->update([
            'status' => 'failed',
            'structural_outcome' => 'fail',
            'structural_reasoning' => 'The build did not complete: database is locked',
            'semantic_outcome' => 'unknown',
            'semantic_reasoning' => 'No document was produced, so there was nothing to judge.',
            'error' => "The lab broke before it could judge: SQLSTATE[HY000]: General error: 5 database is locked\nsecond line",
            'report' => json_encode(['structural' => ['outcome' => 'fail', 'reasoning' => 'The build did not complete: database is locked', 'evidence' => ['no parts']], 'semantic' => ['outcome' => 'unknown', 'reasoning' => 'No document was produced, so there was nothing to judge.', 'evidence' => []], 'observations' => ['document fonts: 3']]),
        ]);

        $this->postJson("/lab/lanes/{$laneId}/report")->assertOk()->assertJsonPath('outcome', 'filed');

        $issue = $this->issues->created[0];
        $this->assertStringContainsString('failed -- structural fail, semantic unjudged -- The lab broke before it could judge', $issue['title']);
        $this->assertStringContainsString('== Semantic verdict: unjudged', $issue['body']);
        $this->assertStringContainsString('No document was produced', $issue['body']);
        $this->assertStringContainsString('  - no parts', $issue['body'], 'the evidence');
        $this->assertStringContainsString("== Observations\n  - document fonts: 3", $issue['body']);
        $this->assertStringContainsString("Lane error:\n  The lab broke before it could judge", $issue['body']);
    }

    public function test_reporting_a_lane_that_does_not_exist_is_a_404(): void
    {
        $this->postJson('/lab/lanes/999999/report')->assertNotFound();
        $this->assertSame([], $this->issues->created);
    }

    // -- the adapters ------------------------------------------------------------

    public function test_the_inbox_sends_one_narrow_call_and_reads_a_refusal_as_undelivered(): void
    {
        Http::fake([
            'http://genie.test/ok' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => "Sent\n\n{\"ok\": true, \"delivered\": 1}"]]]]),
            'http://genie.test/stale' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32602, 'message' => 'Could not determine which terminal to act on.']]),
            'http://genie.test/refused' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => "No such agent\n\n{\"ok\": false}"]]]]),
            // Genie's REAL refusal, in shape: prose that names `{provider}:{name}` BEFORE the JSON.
            'http://genie.test/self' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => "agentinbox failed: No agent matches `claude:fancy`. Reachable agents: claude:weaver. Use `{provider}:{name}`, or `{workspace}:{provider}:{name}` for another workspace.\n\n{\n  \"ok\": false,\n  \"error\": \"No agent matches `claude:fancy`.\"\n}"]]]]),
            'http://genie.test/garbled' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => 'something happened']]]]),
        ]);

        $ok = (new GenieAgentInbox('http://genie.test/ok', 'term-1'))->send('claude:fancy', 'hello');
        $this->assertTrue($ok['ok']);

        Http::assertSent(fn ($request): bool => $request->url() === 'http://genie.test/ok'
            && $request['method'] === 'tools/call'
            && $request['params']['name'] === 'agentinbox'
            && $request['params']['arguments'] === ['action' => 'send', 'to' => 'claude:fancy', 'terminalId' => 'term-1', 'text' => 'hello']);

        $stale = (new GenieAgentInbox('http://genie.test/stale', 'gone'))->send('claude:fancy', 'hello');
        $this->assertFalse($stale['ok']);
        $this->assertStringContainsString('which terminal', $stale['message']);

        $this->assertFalse((new GenieAgentInbox('http://genie.test/refused', 'term-1'))->send('claude:fancy', 'hello')['ok']);

        // The one reported as delivered in production: refused, and with its reason.
        $self = (new GenieAgentInbox('http://genie.test/self', 'term-1'))->send('claude:fancy', 'hello');
        $this->assertFalse($self['ok'], 'A refusal whose prose has braces before its JSON must not read as delivered.');
        $this->assertStringContainsString('No agent matches', $self['message']);

        // No verdict at all is not a delivery.
        $this->assertFalse((new GenieAgentInbox('http://genie.test/garbled', 'term-1'))->send('claude:fancy', 'hello')['ok']);

        $unconfigured = (new GenieAgentInbox('', ''))->send('claude:fancy', 'hello');
        $this->assertFalse($unconfigured['ok']);
        $this->assertStringContainsString('FLABS_GENIE_MCP_URL', $unconfigured['message']);
    }

    public function test_gh_is_called_with_argv_and_the_body_on_stdin(): void
    {
        Process::fake([
            '*' => Process::result(output: "Creating issue in Particle-Academy/fancy-labs\n\nhttps://github.com/Particle-Academy/fancy-labs/issues/42\n"),
        ]);

        $issue = (new GhIssueTracker('Particle-Academy/fancy-labs', 'gh'))->create('[0L] A lane crashed: `rm -rf` $(whoami)', 'body with "quotes"');

        $this->assertSame(['number' => 42, 'url' => 'https://github.com/Particle-Academy/fancy-labs/issues/42'], $issue);
        Process::assertRan(fn ($process): bool => $process->command === ['gh', 'issue', 'create', '--repo', 'Particle-Academy/fancy-labs', '--title', '[0L] A lane crashed: `rm -rf` $(whoami)', '--body-file', '-']
            && $process->input === 'body with "quotes"');

        Process::fake(['*' => Process::result(output: '', errorOutput: 'HTTP 401', exitCode: 1)]);
        $this->expectException(RuntimeException::class);
        (new GhIssueTracker('Particle-Academy/fancy-labs', 'gh'))->create('t', 'b');
    }

    /** @return array<string,mixed> the lane, after its job ran */
    private function runOneLane(string $slug, string $model): array
    {
        $test = (new LabTests)->findBySlug($slug);
        $lanes = (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => $model]]);
        $run = (new LabRuns)->runLane($lanes[0]['id']);
        (new RunLaneJob($run['lanes'][0]['id']))->handle();

        return (new LabRuns)->find($run['id'])['lanes'][0];
    }

    private function lockError(string $runId, string $payload, string $at): LabError
    {
        return new LabError(
            source: LabError::SOURCE_LANE,
            summary: 'A documents lane build crashed',
            exceptionClass: 'Illuminate\\Database\\QueryException',
            message: 'SQLSTATE[HY000]: General error: 5 database is locked (Connection: sqlite, Database: /workspace/fancy-labs\\database\\database.sqlite, SQL: insert into "harness_thread_messages" ("position", "type", "run_id", "payload") values (1, user, '.$runId.', '.$payload.', '.$at.'))',
            context: ['lane_id' => 16, 'run_id' => 16, 'test_id' => 17, 'test' => 'A board memo, as a document'],
        );
    }
}

final class FakeIssues implements IssueTracker
{
    /** @var list<array{title:string, body:string}> */
    public array $created = [];

    /** @var list<array{number:int, body:string}> */
    public array $comments = [];

    /** @var array<int,bool> */
    public array $closed = [];

    public ?string $failCreate = null;

    public function create(string $title, string $body): array
    {
        if ($this->failCreate !== null) {
            throw new RuntimeException($this->failCreate);
        }
        $this->created[] = ['title' => $title, 'body' => $body];
        $n = count($this->created);

        return ['number' => $n, 'url' => 'https://github.com/Particle-Academy/fancy-labs/issues/'.$n];
    }

    public function comment(int $number, string $body): void
    {
        $this->comments[] = ['number' => $number, 'body' => $body];
    }

    public function isOpen(int $number): ?bool
    {
        return ! ($this->closed[$number] ?? false);
    }
}

final class FakeInbox implements AgentInbox
{
    /** @var list<array{to:string, text:string}> */
    public array $sent = [];

    public function send(string $to, string $text): array
    {
        $this->sent[] = ['to' => $to, 'text' => $text];

        return ['ok' => true, 'message' => 'Delivered to '.$to.'.'];
    }
}

/**
 * Stands in for the Prism facade so a build's stream carries events Prism's own
 * fake cannot produce -- an error event the provider ends the stream with.
 */
final class StreamingPrism
{
    /** @param list<object> $events */
    public function __construct(private readonly array $events) {}

    public function text(): PendingRequest
    {
        // Keep Prism's real request construction so Harness can price and
        // admit it; replace only the final stream carrying these test events.
        return new class($this->events) extends PendingRequest
        {
            /** @param list<object> $events */
            public function __construct(private readonly array $events) {}

            public function asStream(): \Generator
            {
                yield from $this->events;
            }
        };
    }
}
