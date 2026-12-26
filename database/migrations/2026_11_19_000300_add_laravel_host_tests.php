<?php

declare(strict_types=1);

use App\Lab\Lanes\TestLanes;
use App\Lab\LaravelHost\LaravelHostBriefs;
use App\Lab\LaravelHost\LaravelHostPackages;
use App\Lab\LaravelHost\LaravelHostRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-19, owner decision q_cd142dc2: build lab tests for four packages no
| lab test covered, so the strict certificate gate (owner, 2026-11-10) can
| release them: fancy-seo, laravel-courses, fancy-mlm-php and fancy-live, each
| with an unreleased Laravel 13 floor on main. One test per package, so one
| package's defect never blocks another's release: fancy-seo-host-v1,
| laravel-courses-host-v1, fancy-mlm-host-v1 and fancy-live-host-v1, each a
| `laravel-host` site test with its own zero-paid reference lane
| (fancy-seo-v1, laravel-courses-v1, fancy-mlm-v1, fancy-live-v1).
|
| Through LabTests (draft, request), the lab's audited path. Approval is
| REQUESTED and NOT given here: an agent approves each afterwards with
| `lab:agent-approve` under the owner's ruling q_0c6611d8 (agents may approve
| zero-paid tests), so the audit names who approved it and why. The author is
| `laravel-host-lane`. Each package's benchmark is defined with
| `php artisan lab:benchmark` and declares no packages: what it covers is
| derived from what its runs loaded. Adds rows only, no table. Idempotent: a
| slug that exists is skipped.
*/
return new class extends Migration
{
    public const AUTHOR = 'laravel-host-lane';

    public function up(): void
    {
        foreach (LaravelHostBriefs::all() as $b) {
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
                kind: LaravelHostRunner::KIND,
            ), self::AUTHOR);

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null,
                'reference' => LaravelHostPackages::spec($b['repo'])['reference']]]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(LaravelHostBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
