<?php

declare(strict_types=1);

use App\Lab\Lanes\TestLanes;
use App\Lab\LaravelHost\LaravelHostBriefs;
use App\Lab\LaravelHost\LaravelHostRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $brief = LaravelHostBriefs::find('fancy-x-files-host-v1');
        if (DB::table('lab_tests')->where('slug', $brief['slug'])->exists()) {
            return;
        }
        $tests = new LabTests;
        $test = $tests->draft(new TestSpec(lab: TestSpec::LAB_SITES, title: $brief['title'], brief: $brief['brief'],
            structural: $brief['structural'], semantic: $brief['semantic'], kind: LaravelHostRunner::KIND), 'fancy-slave-356');
        DB::table('lab_tests')->where('id', $test['id'])->update(['slug' => $brief['slug']]);
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'fancy-x-files-v1']]);
        $tests->requestApproval($test['id']);
    }

    public function down(): void
    {
        $test = (new LabTests)->findBySlug('fancy-x-files-host-v1');
        if ($test !== null) {
            (new LabTests)->delete((int) $test['id']);
        }
    }
};
