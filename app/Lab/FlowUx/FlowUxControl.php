<?php

declare(strict_types=1);

namespace App\Lab\FlowUx;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureRuntime;
use App\Lab\Hermetic;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\LabRunner;
use App\Lab\Lanes\ProcessFlowRuntime;
use App\Lab\Tests\LabTest;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/** The graph checker and UX control execute the same private resolved Flow tree. */
class FlowUxControl
{
    public function run(LabTest $test): array
    {
        FlowUxReference::assertTest($test, ['runtime' => 'node', 'builder' => 'reference', 'model' => null, 'reference' => FlowUxReference::NAME]);
        $selected = AutoCommonCandidate::selected();
        $flowState = (new CandidateInstaller)->state()['fancy-flow'] ?? null;
        $source = (new FixtureRuntime)->npmBase('fancy-flow');
        $fixture = new FlowUxFixture;
        $derived = $fixture->ensure($source, $selected, $flowState['commit'] ?? null);
        $job = $fixture->job($derived);
        Hermetic::install();
        $graph = (new LabRunner(runtime: ProcessFlowRuntime::nodeIn($derived['base'])))->runReference($test, FlowUxReference::graph(), new \DateTimeImmutable);
        $summary = $graph->toArray();
        $summary['flow_ux_definition'] = ['digest' => $test->digest, 'test_id' => $test->testId, 'reference' => FlowUxReference::NAME];
        $package = $job['packages'][FlowUxFixture::FLOW];
        $engine = ['name' => FlowUxFixture::FLOW, 'version' => $package['version'], 'reference' => $package['reference'], 'used_packages' => []];
        if (! $graph->structural->passed()) {
            return ['clean' => false, 'report' => $summary, 'engine' => $engine];
        }
        $directory = rtrim((string) config('lab.flow_ux.root'), '/\\').'/runs/'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($directory);
        $request = $directory.'/job.json';
        $output = $directory.'/result.json';
        $job += ['actor' => 'flow-ux-control', 'payload' => ['label' => 'observed effect', 'value' => 42]];
        File::put($request, json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/node/flow-ux-control.mjs'), $request, $output],
            base_path(), KitProcessEnv::make(':memory:'), null, (int) config('lab.flow_ux.timeout_seconds', 120));
        $process->run();
        $report = is_file($output) ? json_decode(File::get($output), true, flags: JSON_THROW_ON_ERROR) : null;
        $fixture->job($derived);
        if ($selected !== AutoCommonCandidate::selected() || $flowState !== ((new CandidateInstaller)->state()['fancy-flow'] ?? null)
            || $source !== (new FixtureRuntime)->npmBase('fancy-flow')) {
            throw new RuntimeException('A selected Flow UX candidate changed during execution; credit refused.');
        }
        if (! $process->isSuccessful() || ! is_array($report) || ($report['ok'] ?? null) !== true) {
            $summary['structural'] = ['outcome' => 'fail', 'reasoning' => 'The Flow UX control failed; see '.$output, 'evidence' => $report['errors'] ?? []];
            $summary['flow_ux'] = $report;

            return ['clean' => false, 'report' => $summary, 'engine' => $engine];
        }
        $engine['used_packages'] = $fixture->usage($derived, $report);
        $summary['flow_ux'] = $report;
        $summary['flow_ux_fixture'] = ['runtime_sha256' => $derived['runtime_sha256'], 'source_sha256' => $derived['source_sha256'], 'candidate' => $selected, 'receipt' => $output];

        return ['clean' => true, 'report' => $summary, 'engine' => $engine];
    }
}
