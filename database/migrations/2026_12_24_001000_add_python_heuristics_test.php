<?php

declare(strict_types=1);

use App\Lab\Heuristics\HeuristicsBrief;
use App\Lab\Heuristics\HeuristicsRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $brief = HeuristicsBrief::get();
        if (DB::table('lab_tests')->where('slug', $brief['slug'])->exists()) {
            return;
        }
        $tests = new LabTests;
        $draft = $tests->draft(new TestSpec(lab: TestSpec::LAB_SITES, title: $brief['title'], brief: $brief['brief'],
            structural: $brief['structural'], semantic: $brief['semantic'], kind: HeuristicsRunner::KIND), 'fancy');
        DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $brief['slug']]);
        (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => HeuristicsRunner::REFERENCE]]);
        $tests->requestApproval($draft['id']);
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->where('slug', HeuristicsBrief::get()['slug'])->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
