<?php

declare(strict_types=1);

use App\Lab\Lanes\TestLanes;
use App\Lab\LaravelJobs\LaravelJobsBriefs;
use App\Lab\LaravelJobs\LaravelJobsRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-19, for particle-academy/laravel-jobs and @particle-academy/job-board
| (owner, q_7a15982f: laravel-jobs-reference "should be a lab, not a separate
| app. The lab is how we test actual use cases of our packages"):
| laravel-jobs-host-v1, the first lab test covering both, as a `laravel-jobs`
| site test with the zero-paid laravel-jobs-v1 lane. Until now no benchmark
| covered either, so the strict certificate gate (owner, 2026-11-10) refused
| their next releases.
|
| Through LabTests (draft, request), the lab's audited path. Approval is
| REQUESTED and NOT given here: an agent approves it afterwards with
| `lab:agent-approve` under the owner's ruling q_0c6611d8 (agents may approve
| zero-paid tests), so the audit names who approved it and why. Its author is
| `laravel-jobs-lane`. The `laravel-jobs` benchmark bundling it is defined
| with `php artisan lab:benchmark`, and declares no packages: what it covers
| is derived from what its runs loaded. Adds rows only, no table. Idempotent:
| a slug that exists is skipped.
*/
return new class extends Migration
{
    public const AUTHOR = 'laravel-jobs-lane';

    public function up(): void
    {
        foreach (LaravelJobsBriefs::all() as $b) {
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
                kind: LaravelJobsRunner::KIND,
            ), self::AUTHOR);

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => LaravelJobsRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(LaravelJobsBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
