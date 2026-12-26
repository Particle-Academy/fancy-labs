<?php

declare(strict_types=1);

use App\Lab\ConnectorForward\ConnectorForwardBriefs;
use App\Lab\ConnectorForward\ConnectorForwardRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-20: fancy-connector-core 0.16.0 adds the email forward parser
| (TypeScript parseForward, PHP Forward::parse), which fixes a production bug:
| a hand-forward from a user's alias was read as the sender. No lab benchmark
| covered fancy-connector-core, so the strict certificate gate (owner,
| 2026-11-10) refuses its release. One `connector-forward` site test,
| connector-core-forward-v1, with the zero-paid connector-forward-v1 lane.
|
| Through LabTests (draft, request), the lab's audited path. Approval is
| REQUESTED and NOT given here: an agent approves it afterwards with
| `lab:agent-approve` under the owner's ruling q_0c6611d8 (agents may approve
| zero-paid tests), so the audit names who approved it and why. Its author is
| `connector-forward-lane`. It declares no packages: what it covers is derived
| from what its runs loaded. Adds rows only, no table. Idempotent: a slug that
| exists is skipped.
*/
return new class extends Migration
{
    public const AUTHOR = 'connector-forward-lane';

    public function up(): void
    {
        foreach (ConnectorForwardBriefs::all() as $b) {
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
                kind: ConnectorForwardRunner::KIND,
            ), self::AUTHOR);

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => ConnectorForwardRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(ConnectorForwardBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
