<?php

declare(strict_types=1);

namespace App\Lab\AgentFlo;

use LabAgentFlo\DecisionRace;
use LabAgentFlo\EffectLedger;
use LabAgentFlo\NativeCapture;

/** A complete verified native matrix is required; missing data never removes a check. */
final class AgentFloChecks
{
    public static function evaluate(array $matrix, array $candidate, int $exit): array
    {
        require_once base_path('lanes/agent-flo/host/NativeCapture.php');
        require_once base_path('lanes/agent-flo/host/DecisionRace.php');
        require_once base_path('lanes/agent-flo/host/EffectLedger.php');
        $failures = [];
        $steps = [];
        $add = static function (string $backend, string $check, string $detail) use (&$failures): void {
            $failures[] = ['check' => $check, 'backend' => $backend, 'step' => null, 'detail' => $detail];
        };
        if ($exit !== 0 || ($matrix['schema'] ?? null) !== 'agent-flo-matrix-v1') {
            $add('matrix', 'driver', 'The native driver did not return its complete zero-exit matrix.');
        }
        foreach (['memory', 'sqlite'] as $backend) {
            $capture = $matrix['captures'][$backend] ?? [];
            if (($capture['schema'] ?? null) !== 'agent-flo-v1' || ($capture['backend'] ?? null) !== $backend
                || ($capture['external_model_calls'] ?? null) !== 0 || ! in_array($capture['cost_usd'] ?? null, [0, 0.0], true)) {
                $add($backend, 'driver', 'The backend is missing, unverified or not zero-paid.');
            }
            $proof = $capture['candidate'] ?? [];
            if (($proof['name'] ?? null) !== AgentFloPackages::NAME || ($proof['commit'] ?? null) !== ($candidate['commit'] ?? null)
                || preg_match('/^[0-9a-f]{40}$/D', (string) ($candidate['commit'] ?? '')) !== 1) {
                $add($backend, 'candidate', 'The capture did not prove its selected agent-flo commit.');
            }
            foreach (['src/AgentFlo.php', 'src/Tools/FloTools.php', 'src/Proposals/Proposals.php', 'src/Delegations/DelegationStore.php'] as $file) {
                $expected = $candidate['files'][$file] ?? null;
                if (! is_string($expected) || preg_match('/^[0-9a-f]{64}$/D', $expected) !== 1
                    || ($proof['loaded_files'][$file] ?? null) !== $expected) {
                    $add($backend, 'candidate', 'Loaded selected source bytes were not proved: '.$file.'.');
                }
            }
            foreach (['particle-academy/prism' => '0.156.4', 'particle-academy/prism-harness' => '0.26.12'] as $name => $floor) {
                $version = $proof['dependencies'][$name] ?? '';
                if (! is_string($version) || preg_match('/^v?\d+\.\d+\.\d+$/D', $version) !== 1
                    || version_compare(ltrim($version, 'v'), $floor, '<')) {
                    $add($backend, 'dependencies', $name.' did not prove the required security floor.');
                }
            }
            $operations = [];
            $effectSteps = $capture['effect_steps'] ?? [];
            $previous = null;
            $phases = [];
            if (! is_array($effectSteps) || ! array_is_list($effectSteps) || $effectSteps === []) {
                $add($backend, 'effects', 'Every native step must retain its exact effect counts.');
                $effectSteps = [];
            }
            foreach ($effectSteps as $step) {
                if (! is_array($step) || ! EffectLedger::valid($step)
                    || ($previous !== null && ($step['before'] ?? null) !== $previous)) {
                    $add($backend, 'effects', 'A native step has duplicate, missing, discontinuous or malformed effects.');
                }
                $previous = $step['after'] ?? null;
                $phases[] = $step['phase'] ?? null;
            }
            if (array_diff(['bind', 'parent-parked', 'child-ready', 'child-step-0', 'child-complete', 'parent-complete'], $phases) !== []) {
                $add($backend, 'effects', 'The first call and every child/parent boundary must be observed.');
            }
            $attempts = 0;
            foreach ($capture['runs'] ?? [] as $runName => $run) {
                if ($runName !== 'replay') {
                    $groups = $run['effect_groups'] ?? null;
                    $wireSteps = $run['wire_steps'] ?? null;
                    if (! is_int($groups) || $groups < 0 || ! is_array($wireSteps)
                        || ! array_is_list($wireSteps) || count($wireSteps) !== $groups + 1) {
                        $add($backend, 'messages', 'Every buffered child step must retain its message/outcome counts.');
                        $wireSteps = [];
                    }
                    foreach ($wireSteps as $index => $wire) {
                        if (! is_array($wire) || ($wire['groups'] ?? null) !== $index || ($wire['messages'] ?? null) !== 1 + 2 * $index
                            || ! is_array($wire['tool_calls'] ?? null) || ! is_array($wire['tool_results'] ?? null)
                            || ! array_is_list($wire['tool_calls']) || ! array_is_list($wire['tool_results'])
                            || array_filter($wire['tool_calls'], static fn ($id): bool => ! is_string($id)) !== []
                            || $wire['tool_calls'] !== $wire['tool_results'] || count(array_unique($wire['tool_calls'])) !== count($wire['tool_calls'])) {
                            $add($backend, 'messages', 'A buffered step has duplicate, missing or malformed messages/outcomes.');
                        }
                    }
                }
                $operations = [...$operations, ...($run['tools'] ?? [])];
                $transport = $run['transport'] ?? [];
                $attempts += $transport['http_attempts'] ?? 0;
                if (($transport['http_attempts'] ?? null) !== ($transport['scripted_http_requests'] ?? null)
                    || ($transport['external_model_calls'] ?? null) !== 0 || ! in_array($transport['cost_usd'] ?? null, [0, 0.0], true)) {
                    $add($backend, 'transport', 'A native request was refused or did not use the scripted transport.');
                }
            }
            if ($attempts < 1 || ($capture['http_attempts'] ?? null) !== $attempts
                || array_diff(['flo_list', 'flo_get', 'flo_run', 'import_workflow', 'validate_workflow', 'flo_propose', 'list_node_kinds'], $operations) !== []) {
                $add($backend, 'execution', 'Loading classes or probing versions does not prove the required native operations.');
            }
            foreach (NativeCapture::CHECKS as $check) {
                $row = $capture['checks'][$check] ?? [];
                $pass = ($row['pass'] ?? null) === true && is_array($row['observed'] ?? null) && $row['observed'] !== [];
                $steps[] = ['check' => $check, 'backend' => $backend, 'pass' => $pass];
                if (! $pass) {
                    $add($backend, $check, 'The required native control is missing, failed or has no observations.');
                }
            }
            if ($backend === 'sqlite') {
                $races = $capture['checks']['decisions']['observed']['concurrent'] ?? [];
                foreach ([['approve', 'reject'], ['approve', 'approve']] as $index => $actions) {
                    $race = $races[$index] ?? [];
                    if (($race['independent_connections'] ?? null) !== 2 || ($race['barrier_released'] ?? null) !== true
                        || ($race['actions'] ?? null) !== $actions
                        || ! DecisionRace::valid($race['rows'] ?? [], $race['writes'] ?? -1)) {
                        $add($backend, 'decisions', 'Two controlled independent connections did not prove one decision and the exact write count.');
                    }
                }
            }
        }

        return ['steps' => $steps, 'failures' => $failures];
    }
}
