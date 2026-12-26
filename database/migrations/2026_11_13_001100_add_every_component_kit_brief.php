<?php

declare(strict_types=1);

use App\Lab\Certify\Benchmarks;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitCatalogueBrief;
use App\Lab\KitSite\KitSiteRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-13, owner: "the charlotte lab should be able to build a website using
| every single component that is in the kit."
|
| `every-component-kit-v1` (App\Lab\KitSite\KitCatalogueBrief), a NEW kit brief:
| a site placing every island of the kit catalogue fancy-cms-ui generates, plus
| react-fancy Chart's eight kinds and echart nodes (CC-fancy-0035, approved).
| Approved with the zero-paid kit-v1 lane and added to `charlotte-full-kit`.
| The other seventeen are not touched.
|
| Through LabTests (draft, request, approve), the lab's audited path, as every
| authored test is; the lab acts as the owner (owner's ruling for this project).
| Idempotent.
*/
return new class extends Migration
{
    public function up(): void
    {
        $tests = new LabTests;
        $brief = KitBriefs::find(KitCatalogueBrief::SLUG);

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
        // The kit brief stays.
    }
};
