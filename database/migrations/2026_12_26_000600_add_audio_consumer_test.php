<?php

declare(strict_types=1);

use App\Lab\Audio\AudioBrief;
use App\Lab\Audio\AudioRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $brief = AudioBrief::get();
        $tests = new LabTests;
        if ($tests->findBySlug($brief['slug']) !== null) {
            return;
        }
        $test = $tests->draft(new TestSpec(lab: TestSpec::LAB_SITES, title: $brief['title'], brief: $brief['brief'],
            structural: $brief['structural'], semantic: $brief['semantic'], kind: AudioRunner::KIND), 'audio-consumer-lane');
        DB::table('lab_tests')->where('id', $test['id'])->update(['slug' => $brief['slug']]);
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => AudioRunner::REFERENCE]]);
        $tests->requestApproval($test['id']);
    }

    public function down(): void
    {
        // Approval and run history are retained; this is an additive definition.
    }
};
