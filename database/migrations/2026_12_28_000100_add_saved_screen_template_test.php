<?php

declare(strict_types=1);

use App\Lab\Lanes\TestLanes;
use App\Lab\ScreensTemplate\ScreensTemplateBrief;
use App\Lab\ScreensTemplate\ScreensTemplateRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $brief = ScreensTemplateBrief::get();
        $tests = new LabTests;
        if ($tests->findBySlug($brief['slug']) !== null) {
            return;
        }
        $test = $tests->draft(new TestSpec(lab: TestSpec::LAB_SITES, title: $brief['title'], brief: $brief['brief'],
            structural: $brief['structural'], semantic: $brief['semantic'], kind: ScreensTemplateRunner::KIND), 'screens-template-lane');
        DB::table('lab_tests')->where('id', $test['id'])->update(['slug' => $brief['slug']]);
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => ScreensTemplateRunner::REFERENCE]]);
        $tests->requestApproval($test['id']);
    }

    public function down(): void
    {
        // Additive approval definition; preserve the approval and run history.
    }
};
