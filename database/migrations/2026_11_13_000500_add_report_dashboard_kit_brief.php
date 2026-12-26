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
| 2026-11-12, for fancy-cms's report dashboards (phases 1 and 2: the infographic
| nodes and page inputs, fancy-cms#2):
|
| `report-dashboard-kit-v1` (database/data/site_kit_briefs.php), a NEW kit brief
| rather than an amendment: no approved brief binds host data, and giving one
| inputs would change words the owner's runs were judged against. Approved with
| the zero-paid kit-v1 lane and added to `charlotte-full-kit`. The other sixteen
| are not touched.
|
| Through LabTests (draft, request, approve), the lab's audited path, as every
| authored test is; the lab acts as the owner (owner's ruling for this project).
| Idempotent: on a fresh database migration 2026_11_10_000300 already seeds the
| new kit brief, and this only ensures its membership.
*/
return new class extends Migration
{
    public function up(): void
    {
        $tests = new LabTests;
        $brief = KitBriefs::find('report-dashboard-kit-v1');

        $id = DB::table('lab_tests')->where('slug', $brief['slug'])->value('id');
        if ($id === null) {
            $draft = $tests->draft(new TestSpec(
                lab: TestSpec::LAB_SITES,
                title: $brief['title'],
                brief: $brief['brief'],
                structural: $brief['structural'],
                semantic: $brief['semantic'],
                kind: 'site',
            ), 'builtin');
            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $brief['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => KitSiteRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
            $tests->approve($draft['id']);
            $id = $draft['id'];
        }

        $benchmarks = new Benchmarks;
        $full = $benchmarks->find('charlotte-full-kit');
        if ($full !== null && ! in_array((int) $id, $full['tests'], true)) {
            $benchmarks->save('charlotte-full-kit', $full['title'], [...$full['tests'], (int) $id], $full['packages'], $full['description']);
        }
    }

    public function down(): void
    {
        // The kit brief stays: 2026_11_10_000300 seeds it on a fresh database too.
    }
};
