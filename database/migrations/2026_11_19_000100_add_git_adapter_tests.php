<?php

declare(strict_types=1);

use App\Lab\GitAdapter\GitAdapterBriefs;
use App\Lab\GitAdapter\GitAdapterRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-19, owner ruling: certify the fancy-git provider adapters with a lab
| test instead of exempting them. Three `git-adapter` site tests, one per
| provider (git-adapter-github-v1, git-adapter-gitlab-v1,
| git-adapter-bitbucket-v1), each with the zero-paid git-adapter-v1 lane. Until
| now no benchmark covered the adapters, so the strict certificate gate (owner,
| 2026-11-10) refused their releases.
|
| Through LabTests (draft, request), the lab's audited path. Approval is
| REQUESTED and NOT given here: an agent approves each afterwards with
| `lab:agent-approve` under the owner's ruling q_0c6611d8 (agents may approve
| zero-paid tests), so the audit names who approved it and why. Their author is
| `git-adapter-lane`. Each provider's benchmark is defined with
| `php artisan lab:benchmark` and declares no packages: what it covers is
| derived from what its runs loaded. Adds rows only, no table. Idempotent: a
| slug that exists is skipped.
*/
return new class extends Migration
{
    public const AUTHOR = 'git-adapter-lane';

    public function up(): void
    {
        foreach (GitAdapterBriefs::all() as $b) {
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
                kind: GitAdapterRunner::KIND,
            ), self::AUTHOR);

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => GitAdapterRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(GitAdapterBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
