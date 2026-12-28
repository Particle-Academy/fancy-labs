<?php

declare(strict_types=1);

use App\Lab\Lanes\TestLanes;
use App\Lab\LaravelHost\FmsHttpBrief;
use App\Lab\LaravelHost\FmsHttpRunner;
use App\Lab\LaravelHost\LaravelHostRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $brief = FmsHttpBrief::get();
        $tests = new LabTests;
        if ($tests->findBySlug($brief['slug']) !== null) {
            return;
        }
        $test = $tests->draft(new TestSpec(lab: TestSpec::LAB_SITES, title: $brief['title'], brief: $brief['brief'],
            structural: $brief['structural'], semantic: $brief['semantic'], kind: LaravelHostRunner::KIND), 'fms-http-reference');
        DB::table('lab_tests')->where('id', $test['id'])->update(['slug' => $brief['slug']]);
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => FmsHttpRunner::REFERENCE]]);
        $tests->requestApproval($test['id']);
    }

    public function down(): void
    {
        // Additive: retain definitions, approvals and run history.
    }
};
