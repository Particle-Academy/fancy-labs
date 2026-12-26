<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Sidecar\SidecarCandidates;
use App\Lab\Tests\TestSpec;
use Tests\TestCase;

class ScreensAdmissionTest extends TestCase
{
    public function test_screens_has_an_isolated_artifact_store_and_a_required_candidate(): void
    {
        $root = storage_path('framework/testing/screens-admission');
        config(['lab.screens.root' => $root]);
        $this->assertContains('screens', TestSpec::SITE_KINDS, 'A screens test needs its own admitted site kind.');
        $this->assertSame($root.'/candidates', (new SidecarCandidates)->root('fancy-screens'));
        $this->assertContains($root.'/candidates', SidecarCandidates::candidateRoots());
        $this->assertContains('fancy-screens', BenchmarkCandidates::declared('screens'));
    }
}
