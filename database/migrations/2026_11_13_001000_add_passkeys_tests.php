<?php

declare(strict_types=1);

use App\Lab\Lanes\TestLanes;
use App\Lab\Passkeys\PasskeysBriefs;
use App\Lab\Passkeys\PasskeysRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-13, for fancy-passkeys-php, fancy-passkeys-js and fancy-passkeys-ui:
| each brief in database/data/passkeys_briefs.php as an approved `passkeys`
| site test with the zero-paid passkeys-v1 lane.
|
| Through LabTests (draft, request, approve), the lab's audited path, as every
| authored test is; the lab acts as the owner (owner's ruling for this
| project). The `passkeys` benchmark bundling them is defined with
| `php artisan lab:benchmark`, and declares no packages: what it covers is
| derived from what its runs loaded. Idempotent.
*/
return new class extends Migration
{
    public function up(): void
    {
        $tests = new LabTests;
        foreach (PasskeysBriefs::all() as $b) {
            if (DB::table('lab_tests')->where('slug', $b['slug'])->exists()) {
                continue;
            }

            $draft = $tests->draft(new TestSpec(
                lab: TestSpec::LAB_SITES,
                title: $b['title'],
                brief: $b['brief'],
                structural: $b['structural'],
                semantic: $b['semantic'],
                kind: 'passkeys',
            ), 'builtin');

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => PasskeysRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
            $tests->approve($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(PasskeysBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
