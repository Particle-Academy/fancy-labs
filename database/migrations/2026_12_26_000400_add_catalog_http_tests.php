<?php

declare(strict_types=1);

use App\Lab\CatalogHttp\CatalogBrief;
use App\Lab\CatalogHttp\CatalogRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $tests = new LabTests;
        foreach (CatalogRunner::REFERENCES as $kind => $reference) {
            $brief = CatalogBrief::get($kind);
            if ($tests->findBySlug($reference) !== null) {
                continue;
            }
            $test = $tests->draft(new TestSpec(lab: TestSpec::LAB_SITES, title: $brief['title'], brief: $brief['brief'],
                structural: $brief['structural'], semantic: $brief['semantic'], kind: $kind), 'catalog-http-lane');
            DB::table('lab_tests')->where('id', $test['id'])->update(['slug' => $reference]);
            (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => $reference]]);
            $tests->requestApproval($test['id']);
        }
    }

    public function down(): void
    {
        // The additive definition retains approved briefs and run history.
    }
};
