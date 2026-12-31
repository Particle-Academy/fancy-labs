<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\AgentFlo\AgentFloBriefs;
use App\Lab\FlowUx\FlowUxReference;
use App\Lab\HashChain\HashChainBrief;
use App\Lab\HashChain\HashChainRunner;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use App\Lab\TradingCore\TradingCoreRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Agent approval of ZERO-PAID tests (owner, 2026-11-15, ForceTheQuestion
 * q_0c6611d8: "agents may approve zero-paid tests").
 *
 * A test is zero-paid when every lane is a scripted reference that refuses a
 * model review (kit, copilot, sidecar, passkeys, cowork): no lane can make a
 * paid call. Only then may an agent approve it, and the approval records the
 * agent and the ruling, on the test and in lab_test_approvals. A paid test
 * stays person-only, and a lane change that makes an agent-approved test paid
 * sends it back to awaiting approval.
 */
final class AgentApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['local_deployment.data.approval_answers.zero_paid' => 'reply-example-zero-paid']);
    }

    public function test_deployment_reply_provenance_is_recorded_without_changing_the_ruling(): void
    {
        config(['local_deployment.data.approval_answers.zero_paid' => 'reply-example-zero-paid']);
        $test = $this->awaiting([['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'cowork-v1']]);
        $approved = (new LabTests)->approveAsAgent($test['id'], 'fixture-reviewer', 'reviewed');

        $this->assertSame('reply-example-zero-paid', $approved['approval_ruling']['answer']);
        $this->assertSame(LabTests::AGENT_APPROVAL_RULING['question'], $approved['approval_ruling']['question']);
        $this->assertSame($test['digest'], $approved['digest']);
        $legacy = ['question' => LabTests::AGENT_APPROVAL_RULING['question'], 'answer' => 'reply-example-zero-paid',
            'text' => LabTests::AGENT_APPROVAL_RULING['text'], 'at' => LabTests::AGENT_APPROVAL_RULING['at']];
        $this->assertSame(json_encode($legacy, JSON_UNESCAPED_SLASHES), DB::table('lab_tests')->where('id', $test['id'])->value('approval_ruling'));
    }

    public function test_missing_reply_provenance_keeps_the_public_ruling_without_inventing_an_answer(): void
    {
        config(['local_deployment.data.approval_answers' => []]);
        $test = $this->awaiting([['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'cowork-v1']]);
        $approved = (new LabTests)->approveAsAgent($test['id'], 'fixture-reviewer', 'reviewed');

        $this->assertArrayNotHasKey('answer', $approved['approval_ruling']);
        $this->assertSame(LabTests::AGENT_APPROVAL_RULING['question'], $approved['approval_ruling']['question']);
        $this->assertSame('approved', $approved['status']);
    }

    public function test_the_cli_handles_a_missing_optional_reply_without_inventing_provenance(): void
    {
        config(['local_deployment.data.approval_answers' => []]);
        $test = $this->awaiting([['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'cowork-v1']]);

        $this->artisan('lab:agent-approve', ['id' => (string) $test['id'], '--agent' => 'fixture-reviewer', '--note' => 'reviewed'])
            ->expectsOutputToContain(LabTests::AGENT_APPROVAL_RULING['question'])
            ->assertSuccessful();

        $approved = (new LabTests)->find($test['id']);
        $this->assertSame('approved', $approved['status']);
        $this->assertArrayNotHasKey('answer', $approved['approval_ruling']);
    }

    public function test_changing_local_reply_provenance_never_rewrites_an_existing_approval(): void
    {
        config(['local_deployment.data.approval_answers.zero_paid' => 'reply-example-original']);
        $test = $this->awaiting([['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'cowork-v1']]);
        (new LabTests)->approveAsAgent($test['id'], 'fixture-reviewer', 'reviewed');
        $row = DB::table('lab_tests')->where('id', $test['id'])->first();
        $audit = DB::table('lab_test_approvals')->where('test_id', $test['id'])->first();

        config(['local_deployment.data.approval_answers.zero_paid' => 'reply-example-later']);
        (new LabTests)->find($test['id']);

        $this->assertEquals($row, DB::table('lab_tests')->where('id', $test['id'])->first());
        $this->assertEquals($audit, DB::table('lab_test_approvals')->where('test_id', $test['id'])->first());
    }

    public function test_an_agent_approves_a_zero_paid_test_and_the_approval_is_audited_with_the_ruling(): void
    {
        $test = $this->awaiting([['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'cowork-v1']]);

        $approved = (new LabTests)->approveAsAgent($test['id'], 'claude-cowork', 'releases fancy-cowork-js');

        $this->assertSame('approved', $approved['status']);
        $this->assertNotNull($approved['approved_at']);
        $this->assertSame('claude-cowork', $approved['approved_by_agent']);
        $this->assertSame(LabTests::AGENT_APPROVAL_RULING['question'], $approved['approval_ruling']['question']);
        $this->assertSame('reply-example-zero-paid', $approved['approval_ruling']['answer']);

        $audit = DB::table('lab_test_approvals')->get();
        $this->assertCount(1, $audit);
        $this->assertSame($test['id'], (int) $audit[0]->test_id);
        $this->assertSame('agent:claude-cowork', $audit[0]->actor);
        $this->assertSame('approved', $audit[0]->action);
        $this->assertSame($test['digest'], $audit[0]->digest);
        $this->assertStringContainsString('q_0c6611d8', (string) $audit[0]->ruling);
        $this->assertStringContainsString('reply-example-zero-paid', (string) $audit[0]->ruling);
        $this->assertSame('releases fancy-cowork-js', $audit[0]->note);
        $this->assertSame(['cowork-v1'], array_column(json_decode((string) $audit[0]->lanes, true), 'reference'));
    }

    public function test_every_scripted_zero_paid_reference_is_approvable(): void
    {
        foreach (LaneCatalog::ZERO_PAID_REFERENCES as $reference) {
            $test = match ($reference) {
                FlowUxReference::NAME => $this->awaitingFlowUx(),
                AgentFloBriefs::REFERENCE => (new LabTests)->findBySlug(AgentFloBriefs::SLUG),
                HashChainRunner::REFERENCE => (new LabTests)->findBySlug(HashChainBrief::SLUG),
                TradingCoreRunner::REFERENCE => (new LabTests)->findBySlug(TradingCoreRunner::REFERENCE),
                'fms-http-v1' => (new LabTests)->findBySlug('fms-laravel-http-v1'),
                'teachers-aid-v1' => (new LabTests)->findBySlug('teachers-aid-host-v1'),
                'react-native-expo-v1', 'code-editor-browser-v1', 'chart-image-mail-v1', 'screens-template-v1', 'flow-mcp-node-v1', 'catalog-python-v1', 'features-python-v1', 'pdf-reader-python-v1', 'chat-python-v1', 'catalog-node-v1', 'catalog-laravel-v1', 'audio-consumer-v1', 'tui-consumer-v1', 'pwa-lifecycle-v1', 'devtools-panel-v1', 'heuristics-collector-v1', 'terminal-host-v1', 'terminal-pty-v1', 'heuristics-python-v1' => (new LabTests)->findBySlug($reference),
                default => $this->awaiting([['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => $reference]], $reference),
            };
            $this->assertSame('approved', (new LabTests)->approveAsAgent($test['id'], 'agent', 'n')['status'], $reference);
        }
    }

    public function test_the_zero_paid_list_is_exactly_the_catalogue_s_zero_paid_references(): void
    {
        // A reference the catalogue labels "zero paid" and the list omits would be
        // refused needlessly; one the list holds that is not labelled could be paid.
        $labelled = [];
        foreach (LaneCatalog::REFERENCES as $references) {
            foreach ($references as $key => $label) {
                if (str_contains($label, 'zero paid')) {
                    $labelled[] = $key;
                }
            }
        }
        sort($labelled);
        $list = LaneCatalog::ZERO_PAID_REFERENCES;
        sort($list);
        $this->assertSame($labelled, $list);
    }

    public function test_an_agent_is_refused_on_any_paid_lane_and_nothing_changes(): void
    {
        $cowork = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'cowork-v1'];
        $cases = [
            'a model lane' => [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5', 'reference' => null]],
            'one model lane among zero-paid ones' => [$cowork, ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5', 'reference' => null]],
            'a judged reference (premium page)' => [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'premium']],
            'no lanes (a run would get a model starter lane)' => [],
        ];
        foreach ($cases as $name => $lanes) {
            $test = $this->awaiting($lanes, $name);
            try {
                (new LabTests)->approveAsAgent($test['id'], 'agent', 'n');
                $this->fail("an agent approved a test with {$name}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('person', $e->getMessage(), $name);
                $this->assertSame('awaiting_approval', (new LabTests)->find($test['id'])['status'], $name);
            }
        }
        $this->assertSame(0, DB::table('lab_test_approvals')->count());
    }

    public function test_an_agent_approval_needs_a_name_and_an_awaiting_test(): void
    {
        $tests = new LabTests;
        $test = $this->awaiting([['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'cowork-v1']]);

        try {
            $tests->approveAsAgent($test['id'], '  ', 'n');
            $this->fail('approved with no agent name');
        } catch (RuntimeException) {
            $this->assertSame('awaiting_approval', $tests->find($test['id'])['status']);
        }

        $draft = $tests->draft($this->spec('Draft only'), 'builtin');
        (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'cowork-v1']]);
        $this->expectException(RuntimeException::class);
        $tests->approveAsAgent($draft['id'], 'agent', 'n');
    }

    public function test_making_an_agent_approved_test_paid_sends_it_back_for_a_person(): void
    {
        $tests = new LabTests;
        $test = $this->awaiting([['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'cowork-v1']]);
        $tests->approveAsAgent($test['id'], 'agent', 'n');

        (new TestLanes)->add($test['id'], ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5', 'reference' => null]);

        $after = $tests->find($test['id']);
        $this->assertSame('awaiting_approval', $after['status']);
        $this->assertNull($after['approved_by_agent']);
        $this->assertNull($after['approved_at']);
        $this->assertSame(['approved', 'returned'], DB::table('lab_test_approvals')->orderBy('id')->pluck('action')->all());
    }

    public function test_a_person_s_approval_is_untouched_by_a_paid_lane(): void
    {
        $tests = new LabTests;
        $test = $this->awaiting([['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'cowork-v1']]);
        $tests->approve($test['id']);

        (new TestLanes)->add($test['id'], ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5', 'reference' => null]);

        $this->assertSame('approved', $tests->find($test['id'])['status']);
    }

    public function test_the_cli_approves_as_an_agent_and_refuses_a_paid_test(): void
    {
        $free = $this->awaiting([['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'cowork-v1']]);
        $paid = $this->awaiting([['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5', 'reference' => null]], 'paid');

        $this->artisan('lab:agent-approve', ['id' => 'test-'.$free['id'], '--agent' => 'claude-cowork', '--note' => 'release'])
            ->expectsOutputToContain('q_0c6611d8')
            ->expectsOutputToContain('answer reply-example-zero-paid')
            ->assertSuccessful();
        $this->artisan('lab:agent-approve', ['id' => (string) $paid['id'], '--agent' => 'claude-cowork', '--note' => 'release'])
            ->assertFailed();

        $this->assertSame('approved', (new LabTests)->find($free['id'])['status']);
        $this->assertSame('awaiting_approval', (new LabTests)->find($paid['id'])['status']);
    }

    public function test_the_test_page_marks_an_agent_approval_with_the_ruling(): void
    {
        $test = $this->awaiting([['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'cowork-v1']]);
        (new LabTests)->approveAsAgent($test['id'], 'claude-cowork', 'n');

        $this->get("/tests/{$test['id']}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('approval.agent.name', 'claude-cowork')
                ->where('approval.recorded', true)
                ->where('approval.agent.ruling.question', LabTests::AGENT_APPROVAL_RULING['question'])
                ->where('approval.agent.ruling.answer', 'reply-example-zero-paid'));
    }

    private function spec(string $title): TestSpec
    {
        return new TestSpec(lab: 'sites', title: $title, brief: 'b '.$title, structural: 's', semantic: 'm', kind: 'cowork');
    }

    private function awaitingFlowUx(): array
    {
        $store = new LabTests;
        $spec = LabTests::specOf(require database_path('data/flow_ux_control.php'));
        $row = $store->draft($spec, 'unit');
        (new TestLanes)->replace($row['id'], [['runtime' => 'node', 'builder' => 'reference', 'model' => null, 'reference' => FlowUxReference::NAME]]);

        return $store->requestApproval($row['id']);
    }

    /**
     * @param  list<array<string,mixed>>  $lanes
     * @return array<string,mixed>
     */
    private function awaiting(array $lanes, string $title = 'Co-work'): array
    {
        $tests = new LabTests;
        $test = $tests->draft($this->spec($title), 'builtin');
        if ($lanes === []) {
            DB::table('lab_test_lanes')->where('test_id', $test['id'])->delete();
        } else {
            (new TestLanes)->replace($test['id'], $lanes);
        }

        return $tests->requestApproval($test['id']);
    }
}
