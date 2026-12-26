<?php

declare(strict_types=1);

use App\Lab\Advisor\AdvisorBriefs;
use App\Lab\Advisor\AdvisorPlan;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Requests approval only. Neither this migration nor test approval authorizes paid runs. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('lab_tests')->where('slug', AdvisorBriefs::SLUG)->exists()) {
            return;
        }
        $tests = new LabTests;
        $draft = $tests->draft(AdvisorBriefs::spec(), 'showcase-advisor-lab');
        DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => AdvisorBriefs::SLUG]);
        (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => AdvisorPlan::REFERENCE]]);
        $tests->requestApproval($draft['id']);
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->where('slug', AdvisorBriefs::SLUG)->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
