<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\LabCertification;
use App\Lab\Devtools\DevtoolsRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class DevtoolsLaneWiringTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_named_zero_paid_lane_is_defined_and_agent_approval_covers_it(): void
    {
        $tests = new LabTests;
        $test = $tests->findBySlug(DevtoolsRunner::REFERENCE);
        $this->assertNotNull($test);
        $this->assertSame('awaiting_approval', $test['status']);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, DevtoolsRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        $tests->approveAsAgent($test['id'], 'test', 'zero-paid diagnostics consumer');
        $plan = (new LabCertification)->plan('fancy-devtools');
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertTrue($plan['tests'][0]['applicability']['can_load']);
        $this->assertContains(DevtoolsRunner::KIND, RunLaneJob::SELF_CREDITING_NPM);
        $this->assertFalse((new CoverageApplicability)->assess('fancy-devtools', $test, [['runtime' => 'php', 'builder' => 'model', 'model' => 'fixture', 'reference' => null]])['can_load']);
    }
}
