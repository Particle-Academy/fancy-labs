<?php

declare(strict_types=1);

use App\Lab\Lanes\TestLanes;
use App\Lab\Sign\SignBriefs;
use App\Lab\Sign\SignRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-18, for fancy-sign phase 1 (SES, CC-fancy-0036) and the fine-print
| 0.8.0 it renders with: sign-quote-v1, the first lab test covering
| fancy-sign-php, fancy-sign-ui and fine-print, as a `sign` site test with the
| zero-paid sign-v1 lane.
|
| Through LabTests (draft, request), the lab's audited path. Approval is
| REQUESTED and NOT given here: an agent approves it afterwards with
| `lab:agent-approve` under the owner's ruling q_0c6611d8 (agents may approve
| zero-paid tests), so the audit names who approved it and why. Its author is
| `sign-lane`. Adds rows only, no table. Idempotent: a slug that exists is
| skipped.
*/
return new class extends Migration
{
    public const AUTHOR = 'sign-lane';

    public function up(): void
    {
        foreach (SignBriefs::all() as $b) {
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
                kind: SignRunner::KIND,
            ), self::AUTHOR);

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => SignRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(SignBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
