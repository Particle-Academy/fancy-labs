<?php

declare(strict_types=1);

use App\Lab\Certify\Benchmarks;
use App\Lab\Lanes\TestLanes;
use App\Lab\LaravelHost\LaravelHostBriefs;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $brief = LaravelHostBriefs::find('audit-log-host-v1');
        $tests = new LabTests;
        $test = $tests->findBySlug($brief['slug']);
        if ($test === null) {
            $test = $tests->draft(new TestSpec(lab: TestSpec::LAB_SITES, title: $brief['title'], brief: $brief['brief'],
                structural: $brief['structural'], semantic: $brief['semantic'], kind: 'laravel-host'), 'audit-log-lane');
            DB::table('lab_tests')->where('id', $test['id'])->update(['slug' => $brief['slug']]);
            (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'audit-log-v1']]);
            $tests->requestApproval($test['id']);
        }
        $benchmarks = new Benchmarks;
        if ($benchmarks->find('audit-log') === null) {
            $benchmarks->save('audit-log', 'Audit log consumer', [$test['id']], ['fancy-audit-log']);
        }
    }

    public function down(): void
    {
        // Test and approval history are retained. This is an additive definition.
    }
};
