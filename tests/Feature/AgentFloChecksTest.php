<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\AgentFlo\AgentFloChecks;
use Tests\TestCase;

final class AgentFloChecksTest extends TestCase
{
    private function fixture(): array
    {
        $this->assertTrue(class_exists(AgentFloChecks::class), 'The agent-flo capture evaluator is missing.');
        $files = array_fill_keys(['src/AgentFlo.php', 'src/Tools/FloTools.php', 'src/Proposals/Proposals.php',
            'src/Delegations/DelegationStore.php'], str_repeat('b', 64));
        $expected = ['name' => 'particle-academy/agent-flo', 'commit' => str_repeat('a', 40), 'files' => $files];
        $checks = [];
        foreach (['binding', 'privacy', 'taint', 'proposal', 'approval', 'vocabulary', 'candidate', 'replay', 'decisions', 'persistence'] as $name) {
            $checks[$name] = ['pass' => true, 'observed' => ['native' => $name]];
        }
        $proof = ['name' => $expected['name'], 'commit' => $expected['commit'], 'loaded_files' => $files,
            'dependencies' => ['particle-academy/prism' => 'v0.156.4', 'particle-academy/prism-harness' => 'v0.26.12']];
        $effects = [];
        $before = array_fill_keys(['proposals', 'delegations', 'threads', 'tasks', 'jobs', 'messages', 'outcome_rows', 'outcomes', 'flow_creates', 'flow_saves'], 0);
        foreach (['bind' => ['delegations' => 1], 'parent-parked' => ['threads' => 1, 'messages' => 2],
            'child-ready' => ['threads' => 1, 'tasks' => 1, 'messages' => 2],
            'child-step-0' => ['proposals' => 1],
            'child-complete' => ['messages' => 5, 'outcome_rows' => 2, 'outcomes' => 2], 'parent-complete' => ['messages' => 1]] as $phase => $changes) {
            $delta = array_replace(array_fill_keys(array_keys($before), 0), $changes);
            $after = array_map(static fn (string $key): int => $before[$key] + $delta[$key], array_keys($before));
            $after = array_combine(array_keys($before), $after);
            $effects[] = ['phase' => $phase, 'before' => $before, 'after' => $after, 'expected' => $delta];
            $before = $after;
        }
        $capture = ['schema' => 'agent-flo-v1', 'candidate' => $proof, 'checks' => $checks, 'effect_steps' => $effects,
            'runs' => ['control' => ['tools' => ['flo_list', 'flo_get', 'flo_run', 'import_workflow', 'validate_workflow', 'flo_propose', 'list_node_kinds'],
                'effect_groups' => 1, 'effect_steps' => $effects,
                'wire_steps' => [['groups' => 0, 'messages' => 1, 'tool_calls' => [], 'tool_results' => []],
                    ['groups' => 1, 'messages' => 3, 'tool_calls' => ['p'], 'tool_results' => ['p']]],
                'transport' => ['http_attempts' => 24, 'scripted_http_requests' => 24, 'external_model_calls' => 0, 'cost_usd' => 0]]],
            'http_attempts' => 24, 'external_model_calls' => 0, 'cost_usd' => 0];
        $memory = $capture + ['backend' => 'memory'];
        $sqlite = $capture + ['backend' => 'sqlite'];
        $race = ['independent_connections' => 2, 'barrier_released' => true, 'writes' => 1,
            'rows' => [['outcome' => 'decided', 'status' => 'approved'], ['outcome' => 'refused', 'reason' => 'not_open']]];
        $sqlite['checks']['decisions']['observed']['concurrent'] = [$race + ['actions' => ['approve', 'reject']],
            $race + ['actions' => ['approve', 'approve']]];

        return [['schema' => 'agent-flo-matrix-v1', 'captures' => ['memory' => $memory, 'sqlite' => $sqlite]], $expected];
    }

    public function test_a_complete_native_matrix_at_the_selected_bytes_passes(): void
    {
        [$matrix, $candidate] = $this->fixture();
        $judged = AgentFloChecks::evaluate($matrix, $candidate, 0);
        $this->assertSame([], $judged['failures']);
        $this->assertCount(20, $judged['steps']);
    }

    public function test_an_affected_prism_receipt_is_refused_on_each_store(): void
    {
        foreach (['memory', 'sqlite'] as $backend) {
            [$matrix, $candidate] = $this->fixture();
            $matrix['captures'][$backend]['candidate']['dependencies']['particle-academy/prism'] = 'v0.156.3';
            $this->assertContains('dependencies', array_column(AgentFloChecks::evaluate($matrix, $candidate, 0)['failures'], 'check'));
        }
    }

    public function test_a_nonzero_driver_cannot_reuse_a_complete_result(): void
    {
        [$matrix, $candidate] = $this->fixture();
        $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 1)['failures']);
    }

    public function test_duplicate_initial_effects_missing_steps_and_noninteger_counts_never_pass(): void
    {
        foreach (['memory', 'sqlite'] as $backend) {
            foreach (['proposals', 'tasks', 'jobs', 'messages', 'outcome_rows', 'outcomes', 'flow_creates', 'flow_saves'] as $metric) {
                [$matrix, $candidate] = $this->fixture();
                $matrix['captures'][$backend]['effect_steps'][3]['after'][$metric] += 1;
                $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures'], $backend.':'.$metric);
            }
            [$matrix, $candidate] = $this->fixture();
            unset($matrix['captures'][$backend]['effect_steps'][3]);
            $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures'], 'A missing first effect checkpoint must refuse.');
            [$matrix, $candidate] = $this->fixture();
            $matrix['captures'][$backend]['effect_steps'][3]['after']['proposals'] = '1';
            $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures'], 'Counts must be native integers.');
        }
    }

    public function test_buffered_message_history_is_checked_before_its_database_commit(): void
    {
        foreach (['memory', 'sqlite'] as $backend) {
            [$matrix, $candidate] = $this->fixture();
            $matrix['captures'][$backend]['runs']['control']['wire_steps'][1]['messages'] = 4;
            $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures']);
            [$matrix, $candidate] = $this->fixture();
            $matrix['captures'][$backend]['runs']['control']['wire_steps'][1]['tool_results'] = ['p', 'p'];
            $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures']);
            [$matrix, $candidate] = $this->fixture();
            array_pop($matrix['captures'][$backend]['runs']['control']['wire_steps']);
            $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures']);
        }
    }

    public function test_a_missing_backend_or_control_never_shrinks_the_gate(): void
    {
        [$matrix, $candidate] = $this->fixture();
        unset($matrix['captures']['sqlite']);
        $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures']);
        [$matrix, $candidate] = $this->fixture();
        unset($matrix['captures']['memory']['checks']['taint']);
        $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures']);
    }

    public function test_loading_without_native_operations_or_before_provider_proof_earns_nothing(): void
    {
        [$matrix, $candidate] = $this->fixture();
        $matrix['captures']['memory']['runs']['control']['tools'] = [];
        $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures']);
        [$matrix, $candidate] = $this->fixture();
        $matrix['captures']['memory']['http_attempts'] = 0;
        $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures']);
    }

    public function test_stale_or_changed_candidate_bytes_and_unverified_operation_reports_refuse(): void
    {
        [$matrix, $candidate] = $this->fixture();
        $matrix['captures']['memory']['candidate']['commit'] = str_repeat('c', 40);
        $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures']);
        [$matrix, $candidate] = $this->fixture();
        $matrix['captures']['memory']['candidate']['loaded_files']['src/AgentFlo.php'] = str_repeat('d', 64);
        $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures']);
        [$matrix, $candidate] = $this->fixture();
        $matrix['captures']['memory']['schema'] = 'agent-flo-operations-v1';
        $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures']);
    }

    public function test_missing_or_double_winning_concurrent_decisions_and_empty_observations_fail(): void
    {
        [$matrix, $candidate] = $this->fixture();
        unset($matrix['captures']['sqlite']['checks']['decisions']['observed']['concurrent']);
        $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures']);
        [$matrix, $candidate] = $this->fixture();
        $matrix['captures']['sqlite']['checks']['decisions']['observed']['concurrent'][0]['rows'][1] = ['outcome' => 'decided', 'status' => 'rejected'];
        $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures']);
        [$matrix, $candidate] = $this->fixture();
        $matrix['captures']['memory']['checks']['taint']['observed'] = [];
        $this->assertNotSame([], AgentFloChecks::evaluate($matrix, $candidate, 0)['failures']);
    }
}
