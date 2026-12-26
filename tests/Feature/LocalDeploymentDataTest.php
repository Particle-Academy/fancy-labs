<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\LegacyMigrationIdentity;
use ChangeCouncil\Models\Consumer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class LocalDeploymentDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_migration_alias_recognizes_the_exact_previous_ledger_identity(): void
    {
        $name = '2020_01_01_000000_previous_fixture_name';
        DB::table('migrations')->insert(['migration' => $name, 'batch' => 1]);
        $this->assertTrue(LegacyMigrationIdentity::applied(hash('sha256', $name)));
        $this->assertFalse(LegacyMigrationIdentity::applied(hash('sha256', $name.'-other')));
    }

    public function test_the_retained_seed_migration_is_inert_and_preserves_existing_rows(): void
    {
        $existing = Consumer::query()->create(['address' => 'clerk@northstar.example', 'packages' => [], 'watches' => [],
            'silence_policy' => 'escalate', 'whitelisted' => false, 'internal' => false, 'source' => 'declared']);
        $before = $existing->fresh()->getAttributes();
        config(['local_deployment.data.council.consumers' => [['address' => 'unused@harbor.example', 'packages' => []]]]);
        $migration = require database_path('migrations/2026_10_29_000000_seed_change_council_consumers.php');
        $migration->up();
        $migration->down();
        $this->assertSame(1, Consumer::query()->count());
        $this->assertSame($before, $existing->fresh()->getAttributes());
    }
}
