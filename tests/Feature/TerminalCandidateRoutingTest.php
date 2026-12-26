<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\UsedPackages;
use App\Lab\Sidecar\SidecarCandidates;
use Tests\TestCase;

final class TerminalCandidateRoutingTest extends TestCase
{
    public function test_each_terminal_package_is_retained_outside_the_shared_node_install(): void
    {
        config(['lab.terminal.root' => storage_path('framework/testing/terminal-routing')]);
        foreach (['fancy-term-host', 'fancy-pty'] as $repo) {
            $resolved = (new CandidateInstaller)->resolve($repo);
            $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/'.$repo, 'repo' => $repo], $resolved);
            $this->assertSame(config('lab.terminal.root').'/candidates', (new SidecarCandidates)->root($repo));
            $this->assertTrue((new SidecarCandidates)->retainsArtifact($repo));
        }
        $this->assertContains(config('lab.terminal.root').'/candidates', SidecarCandidates::candidateRoots());
    }

    public function test_declared_requirements_and_applicability_do_not_credit_the_peer_closure(): void
    {
        foreach (['host' => 'fancy-term-host', 'pty' => 'fancy-pty'] as $focus => $repo) {
            $kind = 'terminal-'.$focus;
            $test = ['id' => 987, 'lab' => 'sites', 'kind' => $kind, 'slug' => $kind.'-v1'];
            $lane = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => $kind.'-v1'];
            $this->assertSame([$repo], BenchmarkCandidates::declaredFor($test, [$lane]));
            $map = new CoverageApplicability;
            $this->assertTrue($map->assess($repo, $test, [$lane])['can_load']);
            $this->assertFalse($map->assess($focus === 'host' ? 'fancy-pty' : 'fancy-term-host', $test, [$lane])['can_load']);
            $this->assertFalse($map->assess('prism-browser', $test, [$lane])['can_load']);
            $this->assertSame([], UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => $kind]));
        }
    }
}
