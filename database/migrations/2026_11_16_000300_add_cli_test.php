<?php

declare(strict_types=1);

use App\Lab\Cli\CliBriefs;
use App\Lab\Cli\CliRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-16, for fancy-ui-cli (published as fancy-cli): cli-vendor-v1, the
| first lab test that covers the CLI, as a `cli` site test with the zero-paid
| cli-v1 lane. The owner chose to build it rather than exempt the CLI
| (ForceTheQuestion q_a7850008).
|
| Through LabTests (draft, request), the lab's audited path. Approval is
| REQUESTED and NOT given here: approving is a decision, made afterwards with
| `lab:agent-approve` under the owner's ruling q_0c6611d8 (agents may approve
| zero-paid tests), so the audit names who approved it and why. Its author is
| `cli-lane`, not `builtin`. Adds rows only, no table. Idempotent: a slug that
| exists is skipped.
*/
return new class extends Migration
{
    public const AUTHOR = 'cli-lane';

    public function up(): void
    {
        foreach (CliBriefs::all() as $b) {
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
                kind: CliRunner::KIND,
            ), self::AUTHOR);

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => CliRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(CliBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
