<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\AgentFlo\AgentFloPackages;
use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\UsedPackages;
use App\Lab\Sidecar\SidecarCandidates;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class AgentFloCandidateRoutingTest extends TestCase
{
    public function test_the_candidate_is_retained_under_its_own_root_instead_of_shared_vendor(): void
    {
        $this->assertTrue(class_exists(AgentFloPackages::class), 'The agent-flo candidate route is missing.');
        config(['lab.agent_flo.root' => storage_path('framework/testing/agent-flo-route')]);
        $target = (new CandidateInstaller)->resolve('agent-flo');
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/agent-flo', 'repo' => 'agent-flo'], $target);
        $retained = new SidecarCandidates;
        $this->assertSame(config('lab.agent_flo.root').'/candidates', $retained->root('agent-flo'));
        $this->assertContains($retained->root('agent-flo'), SidecarCandidates::candidateRoots());
        $this->assertTrue($retained->retainsArtifact('agent-flo'));
        $this->assertNull(AgentFloPackages::find('another-package'));
    }

    public function test_the_benchmark_names_its_required_candidate_without_inspecting_unrelated_entries(): void
    {
        $this->assertTrue(class_exists(AgentFloPackages::class), 'The agent-flo candidate route is missing.');
        $this->assertSame(['agent-flo'], BenchmarkCandidates::declared('agent-flo'));
        $this->assertSame(['agent-flo'], BenchmarkCandidates::declaredFor(
            ['id' => 1, 'lab' => 'sites', 'kind' => 'agent-flo', 'slug' => 'agent-flo-host-v1'],
            [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'agent-flo-v1', 'model' => null]],
        ));
    }

    public function test_missing_or_wrong_kind_candidate_refuses_readiness_and_keeps_the_registry_bytes(): void
    {
        $this->assertTrue(class_exists(AgentFloPackages::class), 'The agent-flo candidate route is missing.');
        $file = storage_path('framework/testing/agent-flo-route-'.bin2hex(random_bytes(6)).'.json');
        $bytes = json_encode(['agent-flo' => ['kind' => 'composer', 'ecosystem' => 'packagist', 'name' => 'particle-academy/agent-flo'],
            'unrelated' => ['kind' => 'host-path', 'path' => '/unread/stale']], JSON_THROW_ON_ERROR);
        File::ensureDirectoryExists(dirname($file));
        File::put($file, $bytes);
        config(['lab.certify.candidates' => $file]);
        try {
            $readiness = (new BenchmarkCandidates)->assess(
                ['id' => 1, 'lab' => 'sites', 'kind' => 'agent-flo', 'slug' => 'agent-flo-host-v1'],
                [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'agent-flo-v1', 'model' => null]],
            );
            $this->assertTrue($readiness['determined']);
            $this->assertSame(['agent-flo'], $readiness['missing']);
            $this->assertSame($bytes, File::get($file));
        } finally {
            File::delete($file);
        }
    }

    public function test_scripted_provider_dependencies_do_not_gain_an_independent_candidate_requirement(): void
    {
        $test = ['id' => 1, 'lab' => 'sites', 'kind' => 'agent-flo', 'slug' => 'agent-flo-host-v1'];
        $lanes = [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'agent-flo-v1', 'model' => null]];
        $map = new CoverageApplicability;
        $this->assertTrue($map->assess('agent-flo', $test, $lanes)['can_load']);
        foreach (['prism', 'prism-harness', 'fancy-flow-php', 'fancy-flow-mcp'] as $dependency) {
            $this->assertFalse($map->assess($dependency, $test, $lanes)['can_load'], $dependency.' is not selected or independently certified by this control.');
        }
    }

    public function test_the_headless_consumer_never_credits_the_shared_capture_browser(): void
    {
        $this->assertSame([], UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'agent-flo']));
    }
}
