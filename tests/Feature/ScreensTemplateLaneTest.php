<?php

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\ScreensTemplate\ScreensTemplateRunner;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ScreensTemplateLaneTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_saved_screen_is_a_named_zero_paid_reference_awaiting_approval(): void
    {
        $test = (new LabTests)->findBySlug(ScreensTemplateRunner::REFERENCE);
        $this->assertNotNull($test);
        $this->assertSame('awaiting_approval', $test['status']);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, ScreensTemplateRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        $this->assertTrue((new CoverageApplicability)->assess('fancy-template', $test, $lanes)['can_load']);
        $this->assertFalse((new CoverageApplicability)->assess('react-fancy', $test, $lanes)['can_load']);
        $this->assertContains(ScreensTemplateRunner::KIND, RunLaneJob::SELF_CREDITING_NPM);
        (new LabTests)->approveAsAgent($test['id'], 'test', 'zero-paid saved-screen consumer');
    }

    public function test_other_lane_shapes_are_refused_without_calling_a_model(): void
    {
        $test = (new LabTests)->findBySlug(ScreensTemplateRunner::REFERENCE);
        $base = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => ScreensTemplateRunner::REFERENCE];
        foreach ([['model' => 'fixture'], ['builder' => 'model'], ['runtime' => 'node'], ['reference' => 'kit-v1']] as $change) {
            $this->assertNotEmpty(LaneCatalog::errors(array_replace($base, $change), $test));
        }
    }
}
