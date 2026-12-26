<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\Benchmarks;
use App\Lab\Certify\LabCertification;
use App\Lab\Lanes\TestLanes;
use App\Lab\LaravelHost\LaravelHostPackages;
use App\Lab\LaravelHost\LaravelHostScenarios;
use App\Lab\Sidecar\SidecarHost;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AuditLogHostWiringTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_definition_is_awaiting_agent_approval_with_only_one_zero_paid_lane(): void
    {
        $tests = new LabTests;
        $test = $tests->findBySlug('audit-log-host-v1');
        $this->assertNotNull($test);
        $this->assertSame('awaiting_approval', $test['status']);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, 'audit-log-v1'], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        $this->assertSame(['fancy-audit-log'], (new Benchmarks)->find('audit-log')['packages']);
        $tests->approveAsAgent($test['id'], 'test', 'zero-paid consumer contract');
        $plan = (new LabCertification)->plan('fancy-audit-log');
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertTrue($plan['tests'][0]['uses']);
        $this->assertTrue($plan['tests'][0]['applicability']['can_load'], json_encode($plan['tests'][0]['applicability']));
    }

    public function test_the_overlay_is_additive_and_the_script_names_each_native_scenario_once(): void
    {
        $spec = LaravelHostPackages::spec('fancy-audit-log');
        $this->assertSame('App\Providers\LabAuditLogProvider', $spec['provider']);
        $files = SidecarHost::forLaravelHost('fancy-audit-log')->overlayFiles();
        $this->assertArrayHasKey('app/Providers/LabAuditLogProvider.php', $files);
        $this->assertArrayHasKey('database/seeders/LiveServeSeeder.php', $files);
        $this->assertArrayNotHasKey('routes/web.php', $files);
        $this->assertSame(['verify-tamper', 'erase-restore', 'prune'], LaravelHostScenarios::inProcess('fancy-audit-log'));
    }
}
