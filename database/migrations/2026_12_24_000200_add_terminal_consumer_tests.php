<?php

declare(strict_types=1);

use App\Lab\Terminal\TerminalBriefs;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (TerminalBriefs::all() as $brief) {
            if (DB::table('lab_tests')->where('slug', $brief['slug'])->exists()) {
                continue;
            }
            $tests = new LabTests;
            $draft = $tests->draft(new TestSpec(lab: TestSpec::LAB_SITES, title: $brief['title'], brief: $brief['brief'],
                structural: $brief['structural'], semantic: $brief['semantic'], kind: $brief['kind']), 'terminal-consumer-lane');
            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $brief['slug']]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Terminal definitions are audited records; withdraw them through the lab instead of deleting their history.');
    }
};
