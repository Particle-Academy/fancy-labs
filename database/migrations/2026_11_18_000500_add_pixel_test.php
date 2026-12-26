<?php

declare(strict_types=1);

use App\Lab\Lanes\TestLanes;
use App\Lab\Pixel\PixelBriefs;
use App\Lab\Pixel\PixelRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-18, for fancy-pixel 0.5.0 (the badge says "Powered by Fancy", owner
| ruling q_4b32212d) and the fancy-heuristics release that detects both
| wordmarks: pixel-badge-v1, the first lab test covering fancy-pixel and
| fancy-heuristics, as a `pixel` site test with the zero-paid pixel-v1 lane.
| Until now no benchmark covered either, so the strict certificate gate (owner,
| 2026-11-10) refused every release of both.
|
| Through LabTests (draft, request), the lab's audited path. Approval is
| REQUESTED and NOT given here: an agent approves it afterwards with
| `lab:agent-approve` under the owner's ruling q_0c6611d8 (agents may approve
| zero-paid tests), so the audit names who approved it and why. Its author is
| `pixel-lane`. Adds rows only, no table. Idempotent: a slug that exists is
| skipped.
*/
return new class extends Migration
{
    public const AUTHOR = 'pixel-lane';

    public function up(): void
    {
        foreach (PixelBriefs::all() as $b) {
            if (DB::table('lab_tests')->where('slug', $b['slug'])->exists()) {
                continue;
            }

            $tests = new LabTests;
            $draft = $tests->draft(new TestSpec(
                lab: TestSpec::LAB_SITES,
                title: $b['title'],
                brief: $b['brief'],
                structural: $b['structural'],
                semantic: $b['semantic'],
                kind: PixelRunner::KIND,
            ), self::AUTHOR);

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => PixelRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(PixelBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
