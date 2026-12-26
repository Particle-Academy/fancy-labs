<?php

declare(strict_types=1);

use App\Lab\Cowork\CoworkBriefs;
use App\Lab\Cowork\CoworkRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-14, for fancy-cowork-php and agent-integrations' co-work client
| (CC-fancy-0037): each brief in database/data/cowork_briefs.php as an approved
| `cowork` site test with the zero-paid cowork-v1 lane.
|
| Through LabTests (draft, request, approve), the lab's audited path, as the
| passkeys tests were. The `cowork` benchmark bundling them is defined with
| `php artisan lab:benchmark`, and declares no packages: what it covers is
| derived from what its runs loaded. Adds rows only, no table. Idempotent.
*/
return new class extends Migration
{
    public function up(): void
    {
        $tests = new LabTests;
        foreach (CoworkBriefs::all() as $b) {
            if (DB::table('lab_tests')->where('slug', $b['slug'])->exists()) {
                continue;
            }

            $draft = $tests->draft(new TestSpec(
                lab: TestSpec::LAB_SITES,
                title: $b['title'],
                brief: $b['brief'],
                structural: $b['structural'],
                semantic: $b['semantic'],
                kind: 'cowork',
            ), 'builtin');

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => CoworkRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
            $tests->approve($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(CoworkBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
