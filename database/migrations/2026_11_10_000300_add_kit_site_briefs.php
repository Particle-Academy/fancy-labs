<?php

declare(strict_types=1);

use App\Lab\Certify\Benchmarks;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitSiteRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| The fifteen whole-site `-kit-v1` briefs (database/data/site_kit_briefs.php),
| as approved `site` tests in the sites lab, each with ONE lane: the zero-paid
| reference (php:reference:kit-v1). Phase 1 of
| .ai/plans/lab-full-kit-site-benchmark.md runs no model; a model lane is added
| in Phase 2, once each paid session is approved.
|
| Bundled as `charlotte-full-kit`. It declares no packages: what it covers is
| derived from what its runs LOADED. The one-page briefs and `charlotte-website`
| are not touched, so their SiteRsi identity does not move.
|
| Through LabTests rather than raw rows, so the digest and approval timestamps
| are the ones any authored test gets (the owner's ruling for this project is
| that the agent approves the lab's tests).
*/
return new class extends Migration
{
    public function up(): void
    {
        $tests = new LabTests;
        $ids = [];

        foreach (KitBriefs::all() as $b) {
            $existing = DB::table('lab_tests')->where('slug', $b['slug'])->value('id');
            if ($existing !== null) {
                $ids[] = (int) $existing;

                continue;
            }

            $draft = $tests->draft(new TestSpec(
                lab: TestSpec::LAB_SITES,
                title: $b['title'],
                brief: $b['brief'],
                structural: $b['structural'],
                semantic: $b['semantic'],
                kind: 'site',
            ), 'builtin');

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => KitSiteRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
            $tests->approve($draft['id']);
            $ids[] = (int) $draft['id'];
        }

        (new Benchmarks)->save('charlotte-full-kit', 'Charlotte builds a whole site with the whole kit', $ids, [],
            'Fifteen whole-site briefs served by the golden kit host (the starter kit with every published kit package installed) and judged in a real browser: render, console and network, axe, contrast, keyboard and each brief\'s acceptance items. Phase 1 runs the zero-paid reference lane, which certifies the packages its runs loaded.');
    }

    public function down(): void
    {
        DB::table('lab_benchmark_tests')->whereIn('benchmark_id', DB::table('lab_benchmarks')->where('slug', 'charlotte-full-kit')->pluck('id'))->delete();
        DB::table('lab_benchmarks')->where('slug', 'charlotte-full-kit')->delete();

        foreach (DB::table('lab_tests')->whereIn('slug', array_column(KitBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
