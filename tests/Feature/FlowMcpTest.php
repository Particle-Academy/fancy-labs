<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\LabCertification;
use App\Lab\FlowMcp\FlowMcpChecks;
use App\Lab\FlowMcp\FlowMcpRunner;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FlowMcpTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_its_named_reference_is_zero_paid_and_can_credit_the_server(): void
    {
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-flow-mcp-js', 'repo' => 'fancy-flow-mcp-js'],
            (new CandidateInstaller)->resolve('fancy-flow-mcp-js'));
        $tests = new LabTests;
        $test = $tests->findBySlug(FlowMcpRunner::REFERENCE);
        $this->assertNotNull($test);
        $this->assertSame('awaiting_approval', $test['status']);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, FlowMcpRunner::REFERENCE],
            [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        $this->assertContains(FlowMcpRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);
        $this->assertContains(FlowMcpRunner::KIND, RunLaneJob::SELF_CREDITING_NPM);
        $tests->approveAsAgent($test['id'], 'test', 'zero-paid external MCP client');
        $plan = (new LabCertification)->plan('fancy-flow-mcp-js');
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertTrue($plan['tests'][0]['applicability']['can_load']);
        $bad = array_replace($lanes[0], ['runtime' => 'node', 'reference' => 'kit-v1']);
        $this->assertFalse((new CoverageApplicability)->assess('fancy-flow-mcp-js', $test, [$bad])['can_load']);
        $this->assertNotEmpty(LaneCatalog::errors($bad, $test));
    }

    public function test_raw_transport_observations_satisfy_the_contract(): void
    {
        $result = FlowMcpChecks::evaluate(self::good(), 0);
        $this->assertSame([], $result['failures']);
        $this->assertSame(FlowMcpChecks::STEPS, array_column($result['steps'], 'call'));
    }

    public static function defects(): array
    {
        return [
            'lost output' => ['raw-seed', 'outputs', []],
            'wrong output' => ['raw-seed', 'outputs', ['pick' => 'wrong']],
            'valid run refused' => ['raw-seed', 'ok', false],
            'spurious warning' => ['raw-seed', 'warnings', ['misleading']],
            'missing wrapped warning' => ['wrapped-seed', 'warnings', []],
            'validation lies' => ['validate', 'ok', false],
            'unknown node accepted' => ['unknown-kind', 'isError', false],
            'dangling edge accepted' => ['bad-edge', 'isError', false],
            'absent workflow accepted' => ['missing-workflow', 'isError', false],
            'invalid graph ran' => ['invalid-run', 'isError', false],
            'round trip lost graph' => ['readback', 'graph', ['nodes' => [], 'edges' => []]],
            'round trip lost config' => ['export-copy', 'workflow', ['version' => 1, 'graph' => []]],
            'removed workflow still exists' => ['deleted-readback', 'isError', false],
        ];
    }

    #[DataProvider('defects')]
    public function test_each_broken_observation_turns_the_suite_red(string $label, string $key, mixed $value): void
    {
        $capture = self::good();
        if ($key === 'isError') {
            $capture['exchanges'][$label]['response']['result']['isError'] = $value;
        } else {
            $content = &$capture['exchanges'][$label]['response']['result']['content'][0]['text'];
            $json = json_decode($content, true);
            $json[$key] = $value;
            $content = json_encode($json);
        }
        $this->assertNotEmpty(FlowMcpChecks::evaluate($capture, 0)['failures']);
    }

    public function test_partial_drivers_model_attempts_and_unclosed_servers_cannot_pass(): void
    {
        $this->assertNotEmpty(FlowMcpChecks::evaluate([], 0)['failures']);
        $this->assertNotEmpty(FlowMcpChecks::evaluate(self::good(), 9)['failures']);
        foreach (['server_exit' => 1, 'server_stopped' => false, 'network_attempts' => ['blocked'], 'errors' => ['transport broke']] as $key => $value) {
            $this->assertNotEmpty(FlowMcpChecks::evaluate(array_replace(self::good(), [$key => $value]), 0)['failures']);
        }
    }

    public static function good(): array
    {
        $graph = ['nodes' => [['id' => 'hook', 'type' => 'manual_trigger'], ['id' => 'pick', 'type' => 'transform']],
            'edges' => [['source' => 'hook', 'target' => 'pick']]];
        $payloads = [
            'create' => ['workflow_id' => 'contract', 'nodes' => 0, 'edges' => 0],
            'validate' => ['ok' => true, 'issues' => []],
            'raw-seed' => ['ok' => true, 'outputs' => ['pick' => 'REQ-42']],
            'wrapped-seed' => ['warnings' => ['initial_inputs for "hook" is wrapped in "out"']],
            'export' => ['workflow' => ['version' => 1, 'graph' => $graph]],
            'export-copy' => ['workflow' => ['version' => 1, 'graph' => $graph]],
            'import' => ['workflow_id' => 'copy', 'nodes' => 2],
            'source-readback' => ['graph' => $graph], 'readback' => ['graph' => $graph],
            'unknown-kind' => ['error' => 'Unknown kind'], 'bad-edge' => ['error' => 'Missing node'],
            'missing-workflow' => ['error' => 'No workflow'], 'invalid-run' => ['error' => 'does not validate'],
            'delete' => ['deleted' => 'copy'], 'deleted-readback' => ['error' => 'No workflow'],
        ];
        $exchanges = [];
        foreach ($payloads as $label => $json) {
            $exchanges[$label] = ['response' => ['result' => ['content' => [['type' => 'text', 'text' => json_encode($json)]],
                'isError' => in_array($label, ['unknown-kind', 'bad-edge', 'missing-workflow', 'invalid-run', 'deleted-readback'], true)]]];
        }

        return ['schema' => 'flabs.flow-mcp-node.v1', 'protocol' => '2025-11-25',
            'tools' => ['create_workflow', 'list_workflows', 'get_workflow', 'delete_workflow', 'add_node', 'remove_node', 'configure_node', 'connect_nodes', 'remove_edge', 'list_node_kinds', 'describe_node_kind', 'validate_workflow', 'export_workflow', 'import_workflow', 'run_workflow'],
            'exchanges' => $exchanges, 'server_exit' => 0, 'server_stopped' => true, 'network_attempts' => [], 'errors' => []];
    }
}
