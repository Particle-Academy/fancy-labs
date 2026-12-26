<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\UsedPackages;
use App\Lab\ChatPython\ChatChecks;
use App\Lab\ChatPython\ChatRunner;
use App\Lab\ChatPython\ChatUsage;
use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PythonBehaviourFixture;
use Tests\TestCase;

final class ChatPythonTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_selected_python_candidate_has_a_zero_paid_chat_consumer_lane(): void
    {
        $this->assertSame(['ecosystem' => 'pypi', 'name' => 'fancy-chat-core', 'repo' => 'fancy-chat-py'], (new CandidateInstaller)->resolve('fancy-chat-py'));
        $tests = new LabTests;
        $test = $tests->findBySlug(ChatRunner::REFERENCE);
        $this->assertNotNull($test);
        $this->assertSame('awaiting_approval', $test['status']);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, ChatRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        $this->assertContains(ChatRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);
        $tests->approveAsAgent($test['id'], 'test', 'Zero-paid Python chat consumer');
        $plan = (new LabCertification)->plan('fancy-chat-py');
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertTrue($plan['tests'][0]['applicability']['can_load']);
    }

    public function test_the_working_package_passes(): void
    {
        $this->assertSame([], ChatChecks::evaluate(self::good(), 0)['failures']);
    }

    /** Real runs, each of the package with one line of it changed, and the step that must catch it. */
    public static function brokenPackages(): array
    {
        return [
            'access is not asked' => ['access-ignored', 'access'],
            'the reply arrives only when the turn is over' => ['stream-held-back', 'stream'],
            'a decision can be made twice' => ['decided-twice', 'granted'],
            'a refusal counts as a yes' => ['refusal-sent', 'refused'],
            'a deadline is not kept' => ['deadline-ignored', 'expired'],
            'words after a stop are kept' => ['late-words-kept', 'stop'],
            'nothing is written to the file' => ['not-on-file', 'reload'],
        ];
    }

    #[DataProvider('brokenPackages')]
    public function test_a_broken_package_fails_exactly_its_step(string $sabotage, string $step): void
    {
        $run = self::captured($sabotage);
        $this->assertSame($sabotage, $run['sabotage']);
        $this->assertSame([0, [], []], [$run['exit'], $run['capture']['errors'], $run['capture']['host_errors']], 'The broken package runs to the end, so only the checks can catch it.');
        $this->assertSame([$step], array_column(ChatChecks::evaluate($run['capture'], $run['exit'])['failures'], 'check'));
    }

    public static function defects(): array
    {
        return [
            'an open door' => [['calls', 'nobody', 'status'], 200, 'access'],
            'a missing event' => [['stream', 4], null, 'stream'],
            'a repeated event' => [['stream', 6, 'seq'], 6, 'stream'],
            'sent before the decision' => [['waiting', 'granted', 'sent'], 1, 'granted'],
            'sent twice' => [['sent', 1], ['ap_granted', 'approve'], 'granted'],
            'decided by nobody' => [['calls', 'grant', 'body', 'approval', 'decidedBy'], null, 'granted'],
            'no preview' => [['waiting', 'refused', 'thread', 'approvals', 0, 'preview'], [], 'refused'],
            'the agent is not told of a refusal' => [['turns', 5, 'decision'], null, 'refused'],
            'an expired turn left open' => [['reload', 'before', 'expired', 'turns', 0, 'state'], 'awaiting-human', 'expired', 'reload'],
            'a stop reported as done when it was not' => [['calls', 'cancel-stop-late', 'body', 'outcome'], 'ok', 'stop'],
            'an agent never asked to stop' => [['cancels'], [], 'stop'],
            'a thread changed by the reload' => [['reload', 'after', 'talk', 'lastSeq'], 9, 'reload'],
            'the next turn starts over' => [['reload', 'continued', 'messages', 0], null, 'reload'],
            'an error in the app' => [['host_errors'], ['ValueError: x'], 'host'],
            'host left running' => [['host_stopped'], false, 'host'],
        ];
    }

    #[DataProvider('defects')]
    public function test_each_broken_observation_fails_its_step(array $path, mixed $value, string ...$steps): void
    {
        $capture = self::good();
        $at = &$capture;
        foreach ($path as $key) {
            $at = &$at[$key];
        }
        $at = $value;
        $this->assertSame($steps, array_column(ChatChecks::evaluate($capture, 0)['failures'], 'check'));
    }

    public function test_partial_crashed_and_error_hosts_never_pass(): void
    {
        $this->assertNotEmpty(ChatChecks::evaluate([], 0)['failures']);
        $this->assertNotEmpty(ChatChecks::evaluate(self::good(), 7)['failures']);
        $this->assertNotEmpty(ChatChecks::evaluate(array_replace(self::good(), ['errors' => ['incomplete']]), 0)['failures']);
    }

    public function test_the_zero_paid_reference_never_admits_a_model_or_a_different_runtime(): void
    {
        $definition = ['lab' => 'sites', 'kind' => ChatRunner::KIND];
        $valid = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => ChatRunner::REFERENCE];
        $this->assertSame([], LaneCatalog::errors($valid, $definition));
        foreach ([['model' => 'provider-model'], ['builder' => 'model'], ['runtime' => 'node'], ['reference' => 'other-reference']] as $change) {
            $this->assertNotEmpty(LaneCatalog::errors(array_replace($valid, $change), $definition));
        }
    }

    public function test_only_executed_package_bytes_map_to_candidate_credit(): void
    {
        $root = storage_path('framework/testing/fancy-chat-credit-'.bin2hex(random_bytes(5)));
        try {
            $sha = str_repeat('a', 40);
            $report = PythonBehaviourFixture::report($root, 'fancy-chat-core', $sha, 'fancy-chat-py');
            $this->assertSame([['repo' => 'fancy-chat-py', 'name' => 'fancy-chat-core', 'ecosystem' => 'pypi', 'version' => '1.2.3', 'reference' => $sha]], UsedPackages::fromPythonReport($report));
            $report['behaviour']['distributions'] = [];
            $this->assertSame([], UsedPackages::fromPythonReport($report), 'An import or version probe cannot earn this package credit.');
            $this->assertSame([], ChatUsage::collect(['structural' => ['outcome' => 'fail']]), 'Failed consumer behavior never earns credit.');
        } finally {
            (new SafePaths(dirname($root)))->delete($root);
        }
    }

    public function test_a_disabled_process_deadline_refuses_before_starting_any_host(): void
    {
        $root = storage_path('framework/testing/chat_python-deadline-'.bin2hex(random_bytes(5)));
        config(['lab.chat_python.timeout' => 0]);
        try {
            $caught = null;
            try {
                (new ChatRunner)->execute('not-started', $root);
            } catch (\RuntimeException $error) {
                $caught = $error;
            }
            $this->assertInstanceOf(\RuntimeException::class, $caught);
            $this->assertStringContainsString('Invalid process deadline', $caught->getMessage());
        } finally {
            (new SafePaths(dirname($root)))->delete($root);
        }
    }

    public function test_original_consumer_receipts_are_never_overwritten(): void
    {
        $root = storage_path('framework/testing/fancy-chat-preserved-'.bin2hex(random_bytes(5)));
        mkdir($root, recursive: true);
        file_put_contents($root.'/sentinel', 'original');
        try {
            $caught = null;
            try {
                (new ChatRunner)->execute('not-started', $root);
            } catch (\RuntimeException $error) {
                $caught = $error;
            }
            $this->assertInstanceOf(\RuntimeException::class, $caught);
            $this->assertStringContainsString('preserved', $caught->getMessage());
            $this->assertSame('original', file_get_contents($root.'/sentinel'));
        } finally {
            (new SafePaths(dirname($root)))->delete($root);
        }
    }

    /** The unchanged package's own run. */
    public static function good(): array
    {
        return self::captured('good')['capture'];
    }

    private static function captured(string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/chat-python/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
