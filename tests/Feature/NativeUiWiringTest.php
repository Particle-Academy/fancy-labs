<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\LabCertification;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Sidecar\SidecarCandidates;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class NativeUiWiringTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_native_package_has_an_isolated_packed_candidate_route(): void
    {
        $target = (new CandidateInstaller)->resolve('react-native-fancy');
        $this->assertSame('npm', $target['ecosystem']);
        $this->assertSame('@particle-academy/react-native-fancy', $target['name']);
        $this->assertSame(rtrim((string) config('lab.native_ui.root'), '/\\').'/candidates', (new SidecarCandidates)->root('react-native-fancy'));
    }

    public function test_the_new_reference_is_zero_paid_and_waits_for_its_own_approval(): void
    {
        $this->assertContains('react-native-expo-v1', LaneCatalog::ZERO_PAID_REFERENCES);
        $row = (new LabTests)->findBySlug('react-native-expo-v1');
        $this->assertNotNull($row);
        $this->assertSame('react-native', $row['kind']);
        $this->assertSame('awaiting_approval', $row['status']);
        $this->assertStringContainsString('TalkBack', $row['brief']);
        $this->assertStringContainsString('VoiceOver', $row['brief']);
        $this->assertStringContainsString('real phone', $row['brief']);
        $lanes = (new TestLanes)->forTest($row['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, 'react-native-expo-v1'], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        (new LabTests)->approveAsAgent($row['id'], 'test', 'zero-paid native consumer');
        $plan = (new LabCertification)->plan('react-native-fancy');
        $this->assertSame([$row['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertTrue($plan['tests'][0]['applicability']['can_load']);
        $this->assertFalse((new CoverageApplicability)->assess('react-native-fancy', $row, [['runtime' => 'php', 'builder' => 'model', 'model' => 'fixture', 'reference' => null]])['can_load']);
    }
}
