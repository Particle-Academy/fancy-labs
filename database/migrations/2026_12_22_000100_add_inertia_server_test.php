<?php

declare(strict_types=1);

use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $brief = require database_path('data/inertia_server_brief.php');
        if (DB::table('lab_tests')->where('slug', $brief['slug'])->exists()) {
            return;
        }
        $tests = new LabTests;
        $test = $tests->draft(new TestSpec(lab: 'sites', title: $brief['title'], brief: $brief['brief'],
            structural: $brief['structural'], semantic: $brief['semantic'], kind: 'inertia-server'), 'fancy-slave-359');
        DB::table('lab_tests')->where('id', $test['id'])->update(['slug' => $brief['slug']]);
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'inertia-server-v1']]);
        $tests->requestApproval($test['id']);
    }

    public function down(): void
    {
        $test = (new LabTests)->findBySlug('fancy-inertia-server-v1');
        if ($test !== null) {
            (new LabTests)->delete((int) $test['id']);
        }
    }
};
