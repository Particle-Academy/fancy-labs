<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\LabCertification;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CodeEditorLaneWiringTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_named_editor_reference_is_awaiting_agent_approval_and_zero_paid(): void
    {
        $tests = new LabTests;
        $test = $tests->findBySlug('code-editor-browser-v1');
        $this->assertNotNull($test);
        $this->assertSame('awaiting_approval', $test['status']);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, 'code-editor-browser-v1'], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        $this->assertContains('code-editor-browser-v1', LaneCatalog::ZERO_PAID_REFERENCES);
        $tests->approveAsAgent($test['id'], 'test', 'real keyboard controls, zero paid');
        $this->assertContains($test['id'], array_column(array_column((new LabCertification)->plan('fancy-code')['tests'], 'test'), 'id'));
        $this->assertTrue((new CoverageApplicability)->assess('fancy-code', $test, $lanes)['can_load']);
        $this->assertFalse((new CoverageApplicability)->assess('fine-print', $test, $lanes)['can_load']);
        $this->assertFalse((new CoverageApplicability)->assess('fancy-code', $test, [['runtime' => 'php', 'builder' => 'model', 'model' => 'fixture', 'reference' => null]])['can_load']);
    }
}
