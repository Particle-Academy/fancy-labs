<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ReportZeroLearningJob;
use App\Jobs\RunLaneJob;
use App\Lab\Feedback\AgentInbox;
use App\Lab\Feedback\GhIssueTracker;
use App\Lab\Feedback\IssueTracker;
use App\Lab\Feedback\LabError;
use App\Lab\Feedback\ZeroLearningReporter;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\TestLanes;
use App\Lab\LearningStore;
use App\Lab\ReviewInbox;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use RuntimeException;
use Tests\TestCase;

final class IssueReportingRequiresDestinationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['flabs.report_lab_errors' => true, 'flabs.issue_repo' => '', 'flabs.feedback_agent' => 'example:reviewer']);
        $issues = Mockery::mock(IssueTracker::class);
        foreach (['create', 'comment', 'isOpen'] as $method) {
            $issues->shouldNotReceive($method);
        }
        $inbox = Mockery::mock(AgentInbox::class);
        $inbox->shouldNotReceive('send');
        $this->app->instance(IssueTracker::class, $issues);
        $this->app->instance(AgentInbox::class, $inbox);
        Http::fake();
        Process::fake();
    }

    public function test_no_repository_records_the_complete_error_locally_and_counts_repeats_without_egress(): void
    {
        $error = new LabError(LabError::SOURCE_OVERSEER, 'A local failure', RuntimeException::class, 'Keep this complete error', ['turn_id' => 'example-turn'], trace: 'owned.php:12');
        $reporter = app(ZeroLearningReporter::class);
        foreach ([1, 2] as $count) {
            $result = $reporter->report($error);
            $this->assertSame('unconfigured', $result['outcome']);
            $this->assertStringContainsString('No issue repository is configured', $result['error']);
            $this->assertNull($result['issue_url']);
            $this->assertNull($result['notified']);
            $row = DB::table('zero_learning_reports')->sole();
            $this->assertSame($count, (int) $row->occurrences);
            $stored = json_decode($row->last_context, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($error->message, $stored['error']['message']);
            $this->assertSame($error->trace, $stored['error']['trace']);
            $this->assertSame($error->context, $stored['context']);
        }
        Process::assertNothingRan();
        Http::assertNothingSent();
    }

    public function test_a_worker_failure_stays_local_and_the_lane_says_the_repository_is_unconfigured(): void
    {
        Queue::fake();
        $laneId = $this->lane();
        (new RunLaneJob($laneId))->failed(new RuntimeException('The owned worker was interrupted'));
        Queue::assertPushed(ReportZeroLearningJob::class);
        Queue::pushed(ReportZeroLearningJob::class)->sole()->handle(app(ZeroLearningReporter::class));
        $this->assertSame('failed', DB::table('lab_lanes')->where('id', $laneId)->value('status'));
        $this->assertStringContainsString('interrupted', DB::table('lab_lanes')->where('id', $laneId)->value('error'));
        $note = DB::table('lab_lane_activities')->where('lane_id', $laneId)->where('kind', 'lane.0l')->sole();
        $this->assertStringContainsString('No issue repository is configured', $note->summary);
        $this->assertDatabaseCount('zero_learning_reports', 1);
        Process::assertNothingRan();
        Http::assertNothingSent();
    }

    public function test_the_report_button_records_locally_and_returns_a_clear_configuration_result(): void
    {
        Queue::fake();
        $laneId = $this->lane();
        DB::table('lab_lanes')->where('id', $laneId)->update(['status' => 'failed', 'error' => 'A made-up local failure']);
        $this->postJson('/lab/lanes/'.$laneId.'/report')->assertOk()
            ->assertJsonPath('outcome', 'unconfigured')->assertJsonPath('issue_url', null)
            ->assertJsonPath('error', 'No issue repository is configured.');
        $this->assertDatabaseCount('zero_learning_reports', 1);
        Process::assertNothingRan();
        Http::assertNothingSent();
    }

    public function test_a_crashed_build_uses_the_same_local_only_reporting_path(): void
    {
        Queue::fake();
        Prism::fake([TextResponseFake::make()->withText('A made-up response')]);
        $test = (new LabTests)->findBySlug('board-memo-document');
        $definitions = (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5']]);
        $laneId = (int) (new LabRuns)->runLane($definitions[0]['id'])['lanes'][0]['id'];
        Schema::drop('harness_thread_messages');
        (new RunLaneJob($laneId))->handle();
        Queue::pushed(ReportZeroLearningJob::class)->sole()->handle(app(ZeroLearningReporter::class));
        $this->assertSame('failed', DB::table('lab_lanes')->where('id', $laneId)->value('status'));
        $this->assertStringContainsString('No issue repository is configured', DB::table('lab_lane_activities')->where('lane_id', $laneId)->where('kind', 'lane.0l')->sole()->summary);
        $this->assertDatabaseCount('zero_learning_reports', 1);
        Process::assertNothingRan();
        Http::assertNothingSent();
    }

    public function test_disabling_reporting_preserves_an_existing_issue_identity_without_querying_it(): void
    {
        $error = new LabError(LabError::SOURCE_MANUAL, 'Local test', null, 'A made-up error');
        $reporter = app(ZeroLearningReporter::class);
        $reporter->report($error);
        DB::table('zero_learning_reports')->update(['issue_number' => 42, 'issue_url' => 'https://example.com/issues/42', 'state' => 'filed']);
        $result = $reporter->report($error);
        $this->assertSame('unconfigured', $result['outcome']);
        $this->assertNull($result['issue_url']);
        $row = DB::table('zero_learning_reports')->sole();
        $this->assertSame(42, (int) $row->issue_number);
        $this->assertSame('https://example.com/issues/42', $row->issue_url);
        $this->assertSame('filed', $row->state);
        $this->assertSame(2, (int) $row->occurrences);
        Process::assertNothingRan();
        Http::assertNothingSent();
    }

    public function test_a_configured_repository_does_not_implicitly_notify_an_agent(): void
    {
        config(['flabs.issue_repo' => 'example-owner/private-reports', 'flabs.feedback_agent' => '']);
        $issues = Mockery::mock(IssueTracker::class);
        $issues->shouldReceive('create')->once()->andReturn(['number' => 1, 'url' => 'https://example.com/issues/1']);
        $this->app->instance(IssueTracker::class, $issues);
        $result = app(ZeroLearningReporter::class)->report(new LabError(LabError::SOURCE_MANUAL, 'Local test', null, 'A made-up error'));
        $this->assertSame('filed', $result['outcome']);
        $this->assertFalse($result['notified']['ok']);
        $this->assertStringContainsString('No feedback agent is configured', $result['notified']['message']);
        Http::assertNothingSent();
    }

    public function test_an_unconfigured_review_recipient_is_recorded_locally_without_a_message(): void
    {
        config(['flabs.review_agent_id' => '', 'flabs.feedback_agent' => '']);
        $directory = storage_path('framework/testing/review-destination-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($directory);
        $path = $directory.'/0L-0001.md';
        config(['lab.learnings_path' => $directory]);
        File::put($path, "---\nid: 0L-0001\ntitle: Invented finding\n---\n\nA local finding.\n");
        try {
            $result = (new ReviewInbox)->send('0L-0001');
            $this->assertFalse($result['ok']);
            $this->assertStringContainsString('No feedback agent is configured', $result['message']);
            $this->assertNotEmpty((new LearningStore)->find('0L-0001')['reviewRequested']);
            Http::assertNothingSent();
        } finally {
            File::delete($path);
            rmdir($directory);
        }
    }

    public function test_the_issue_adapter_never_infers_a_repository_from_its_working_directory(): void
    {
        $tracker = new GhIssueTracker('   ');
        foreach (['create', 'comment', 'isOpen'] as $method) {
            try {
                match ($method) {
                    'create' => $tracker->create('A title', 'A body'),
                    'comment' => $tracker->comment(1, 'A body'),
                    default => $tracker->isOpen(1),
                };
                $this->fail('An unconfigured issue adapter must refuse '.$method.'.');
            } catch (RuntimeException $error) {
                $this->assertSame('No issue repository is configured.', $error->getMessage());
            }
        }
        Process::assertNothingRan();
    }

    private function lane(): int
    {
        $test = (new LabTests)->findBySlug('batch-scoring');
        $definitions = (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-haiku-5-5']]);

        return (int) (new LabRuns)->runLane($definitions[0]['id'])['lanes'][0]['id'];
    }
}
