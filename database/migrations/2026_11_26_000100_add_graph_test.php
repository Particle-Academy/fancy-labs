<?php

declare(strict_types=1);

use App\Lab\Graph\GraphBriefs;
use App\Lab\Graph\GraphRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-26, for the first release of @particle-academy/fancy-graph (change
| CC-fancy-0062): graph-views-v1, the first lab test covering fancy-graph, as a
| `graph` site test with the zero-paid graph-v1 lane. Every built-in view (four
| 2D, three 3D) in a real browser through the package's public API. Without it
| the strict certificate gate (owner, 2026-11-10) refuses every fancy-graph
| release.
|
| Through LabTests (draft, request), the lab's audited path. Approval is
| REQUESTED and NOT given here: an agent approves it afterwards with
| `lab:agent-approve` under the owner's ruling q_0c6611d8 (agents may approve
| zero-paid tests), so the audit names who approved it and why. Its author is
| `graph-lane`. Adds rows only, no table. Idempotent: a slug that exists is
| skipped.
*/
return new class extends Migration
{
    public const AUTHOR = 'graph-lane';

    public function up(): void
    {
        foreach (GraphBriefs::all() as $b) {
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
                kind: GraphRunner::KIND,
            ), self::AUTHOR);

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => GraphRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(GraphBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
