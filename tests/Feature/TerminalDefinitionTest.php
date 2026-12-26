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

final class TerminalDefinitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_definitions_only_request_approval_with_their_own_zero_paid_controller_lane(): void
    {
        foreach (['terminal-host', 'terminal-pty'] as $kind) {
            $this->assertContains($kind, TestSpec::SITE_KINDS);
            $this->assertContains($kind.'-v1', LaneCatalog::ZERO_PAID_REFERENCES);
            $row = DB::table('lab_tests')->where('slug', $kind.'-v1')->first();
            $this->assertNotNull($row);
            $this->assertSame($kind, $row->kind);
            $this->assertSame(LabTests::STATUS_AWAITING, $row->status);
            $this->assertNull($row->approved_at);
            $lanes = (new TestLanes)->forTest((int) $row->id);
            $this->assertCount(1, $lanes);
            $this->assertSame('php', $lanes[0]['runtime']); // Site controller; its consumer is Node.
            $this->assertSame('reference', $lanes[0]['builder']);
            $this->assertNull($lanes[0]['model']);
            $this->assertSame($kind.'-v1', $lanes[0]['reference']);
            $this->assertTrue((new LabTests)->isZeroPaid((int) $row->id));
        }
        (require database_path('migrations/2026_12_24_000200_add_terminal_consumer_tests.php'))->up();
        $this->assertSame(2, DB::table('lab_tests')->whereIn('slug', ['terminal-host-v1', 'terminal-pty-v1'])->count());
    }

    public function test_a_terminal_reference_cannot_be_attached_to_another_kind_or_model_or_controller_runtime(): void
    {
        foreach (['terminal-host', 'terminal-pty'] as $kind) {
            $test = ['lab' => 'sites', 'kind' => $kind];
            $lane = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => $kind.'-v1'];
            $this->assertSame([], LaneCatalog::errors($lane, $test));
            foreach ([array_replace($lane, ['runtime' => 'node']),
                array_replace($lane, ['model' => 'claude-sonnet-5-5']),
                array_replace($lane, ['builder' => 'model', 'model' => 'claude-sonnet-5-5'])] as $invalid) {
                $this->assertNotSame([], LaneCatalog::errors($invalid, $test));
            }
            $this->assertNotSame([], LaneCatalog::errors($lane, ['lab' => 'sites', 'kind' => 'site']));
            $this->assertNotSame([], LaneCatalog::errors($lane, ['lab' => 'sites', 'kind' => $kind === 'terminal-host' ? 'terminal-pty' : 'terminal-host']));
        }
    }
}
