<?php

declare(strict_types=1);

use App\Lab\Lanes\TestLanes;
use App\Lab\Sidecar\SidecarBriefs;
use App\Lab\Sidecar\SidecarRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-12, for fancy-service-token (PHP signer), fancy-service-token-py and
| fancy-service-token-js: each brief in database/data/sidecar_briefs.php as an
| approved `sidecar` site test with the zero-paid sidecar-v1 lane.
|
| Through LabTests (draft, request, approve), the lab's audited path, as every
| authored test is; the lab acts as the owner (owner's ruling for this
| project). The `sidecar-auth` benchmark bundling them is defined with
| `php artisan lab:benchmark`, and declares no packages: what it covers is
| derived from what its runs loaded. Idempotent.
*/
return new class extends Migration
{
    public function up(): void
    {
        $tests = new LabTests;
        foreach (SidecarBriefs::all() as $b) {
            if (DB::table('lab_tests')->where('slug', $b['slug'])->exists()) {
                continue;
            }

            $draft = $tests->draft(new TestSpec(
                lab: TestSpec::LAB_SITES,
                title: $b['title'],
                brief: $b['brief'],
                structural: $b['structural'],
                semantic: $b['semantic'],
                kind: 'sidecar',
            ), 'builtin');

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => SidecarRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
            $tests->approve($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(SidecarBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
