<?php

declare(strict_types=1);

use App\Lab\FunLab\FunLabBriefs;
use App\Lab\FunLab\FunLabRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-17, for laravel-fun-lab 0.8.0 and the Node and Python twins the owner
| approved (q_571dafd9): fun-lab-quest-v1, the first lab test that covers
| laravel-fun-lab, as a `fun-lab` site test with the zero-paid fun-lab-v1 lane.
|
| Through LabTests (draft, request), the lab's audited path. Approval is
| REQUESTED and NOT given here: approving is a decision, made afterwards with
| `lab:agent-approve` under the owner's ruling q_0c6611d8 (agents may approve
| zero-paid tests), so the audit names who approved it and why. Its author is
| `fun-lab-lane`, not `builtin`. Adds rows only, no table. Idempotent: a slug
| that exists is skipped.
*/
return new class extends Migration
{
    public const AUTHOR = 'fun-lab-lane';

    public function up(): void
    {
        foreach (FunLabBriefs::all() as $b) {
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
                kind: FunLabRunner::KIND,
            ), self::AUTHOR);

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => FunLabRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(FunLabBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
