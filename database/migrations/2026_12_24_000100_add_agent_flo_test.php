<?php

declare(strict_types=1);

use App\Lab\AgentFlo\AgentFloBriefs;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Additive draft/request only. Independent code review precedes agent approval. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (AgentFloBriefs::all() as $brief) {
            if (DB::table('lab_tests')->where('slug', $brief['slug'])->exists()) {
                continue;
            }
            $tests = new LabTests;
            $draft = $tests->draft(new TestSpec(lab: TestSpec::LAB_SITES,
                title: $brief['title'], brief: $brief['brief'], structural: $brief['structural'],
                semantic: $brief['semantic'], kind: AgentFloBriefs::KIND), 'agent-flo-lane');
            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $brief['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference',
                'model' => null, 'reference' => AgentFloBriefs::REFERENCE]]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->where('slug', AgentFloBriefs::SLUG)->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
