<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AgentFloDefinitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_new_control_requests_approval_with_only_its_zero_paid_php_reference(): void
    {
        $this->assertContains('agent-flo', TestSpec::SITE_KINDS);
        $this->assertContains('agent-flo-v1', LaneCatalog::ZERO_PAID_REFERENCES);
        $row = DB::table('lab_tests')->where('slug', 'agent-flo-host-v1')->first();
        $this->assertNotNull($row);
        $this->assertSame('agent-flo', $row->kind);
        $this->assertSame(LabTests::STATUS_AWAITING, $row->status);
        $this->assertNull($row->approved_at);
        $lanes = (new TestLanes)->forTest((int) $row->id);
        $this->assertCount(1, $lanes);
        $this->assertSame('php', $lanes[0]['runtime']);
        $this->assertSame('reference', $lanes[0]['builder']);
        $this->assertNull($lanes[0]['model']);
        $this->assertSame('agent-flo-v1', $lanes[0]['reference']);
        (require database_path('migrations/2026_12_24_000100_add_agent_flo_test.php'))->up();
        $this->assertSame(1, DB::table('lab_tests')->where('slug', 'agent-flo-host-v1')->count());
    }

    public function test_the_reference_cannot_be_used_for_a_different_kind_or_model_lane(): void
    {
        $this->assertContains('agent-flo', TestSpec::SITE_KINDS);
        $test = ['lab' => 'sites', 'kind' => 'agent-flo'];
        $lane = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'agent-flo-v1'];
        $this->assertSame([], LaneCatalog::errors($lane, $test));
        $this->assertNotSame([], LaneCatalog::errors($lane, ['lab' => 'sites', 'kind' => 'site']));
        $this->assertNotSame([], LaneCatalog::errors(array_replace($lane, ['runtime' => 'node']), $test));
        $this->assertNotSame([], LaneCatalog::errors(array_replace($lane, ['builder' => 'model', 'model' => 'claude-sonnet-5-5']), $test));
    }

    public function test_every_new_driver_bound_is_an_explicit_lab_configuration_value(): void
    {
        foreach (['timeout' => 180, 'max_steps' => 12, 'max_responses' => 128,
            'max_result_bytes' => 65536, 'max_evidence_bytes' => 1048576,
            'race_timeout' => 15, 'race_poll_ms' => 10, 'sqlite_busy_timeout_ms' => 10000] as $name => $value) {
            $this->assertSame($value, config('lab.agent_flo.'.$name), $name);
        }
    }
}
