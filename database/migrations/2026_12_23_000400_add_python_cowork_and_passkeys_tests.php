<?php

declare(strict_types=1);

use App\Lab\Cowork\CoworkBriefs;
use App\Lab\Cowork\CoworkRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Passkeys\PasskeysBriefs;
use App\Lab\Passkeys\PasskeysRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| cowork-python-v1 and passkeys-python-v1: the Python legs of the `cowork` and
| `passkeys` benchmarks, two NEW tests beside the ones that exist, each awaiting
| its own approval. Approval is requested and never given here. The lane runtime is
| `php`, the lab's side; the backend under test is the brief's. Adds rows only.
| Idempotent: a slug that exists is skipped.
*/
return new class extends Migration
{
    public function up(): void
    {
        $tests = new LabTests;
        foreach ($this->briefs() as [$kind, $reference, $brief]) {
            if (DB::table('lab_tests')->where('slug', $brief['slug'])->exists()) {
                continue;
            }
            $draft = $tests->draft(new TestSpec(lab: TestSpec::LAB_SITES, title: $brief['title'], brief: $brief['brief'],
                structural: $brief['structural'], semantic: $brief['semantic'], kind: $kind), 'fancy');
            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $brief['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => $reference]]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        foreach ($this->briefs() as [, , $brief]) {
            foreach (DB::table('lab_tests')->where('slug', $brief['slug'])->pluck('id') as $id) {
                (new LabTests)->delete((int) $id);
            }
        }
    }

    /** @return list<array{0:string, 1:string, 2:array<string,string>}> */
    private function briefs(): array
    {
        return [
            [CoworkRunner::KIND, CoworkRunner::REFERENCE, CoworkBriefs::find('cowork-python-v1')],
            [PasskeysRunner::KIND, PasskeysRunner::REFERENCE, PasskeysBriefs::find('passkeys-python-v1')],
        ];
    }
};
