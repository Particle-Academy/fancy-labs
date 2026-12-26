<?php

declare(strict_types=1);

use App\Lab\HttpGuard\HttpGuardBriefs;
use App\Lab\HttpGuard\HttpGuardRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-18, for fancy-http-guard, fancy-http-guard-py and fancy-http-errors
| 0.1.0 (CC-fancy-0031, request guards and one error envelope):
| http-guard-envelope-v1, the first lab test covering all three, as an
| `http-guard` site test with the zero-paid http-guard-v1 lane. Until now no
| benchmark covered them, so the strict certificate gate (owner, 2026-11-10)
| refused their first releases.
|
| Through LabTests (draft, request), the lab's audited path. Approval is
| REQUESTED and NOT given here: an agent approves it afterwards with
| `lab:agent-approve` under the owner's ruling q_0c6611d8 (agents may approve
| zero-paid tests), so the audit names who approved it and why. Its author is
| `http-guard-lane`. The `http-guard` benchmark bundling it is defined with
| `php artisan lab:benchmark`, and declares no packages: what it covers is
| derived from what its runs loaded. Adds rows only, no table. Idempotent: a
| slug that exists is skipped.
*/
return new class extends Migration
{
    public const AUTHOR = 'http-guard-lane';

    public function up(): void
    {
        foreach (HttpGuardBriefs::all() as $b) {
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
                kind: HttpGuardRunner::KIND,
            ), self::AUTHOR);

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => HttpGuardRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(HttpGuardBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
