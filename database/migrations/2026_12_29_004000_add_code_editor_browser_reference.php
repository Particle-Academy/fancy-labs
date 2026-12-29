<?php

declare(strict_types=1);

use App\Lab\CodeEditor\CodeEditorBrief;
use App\Lab\CodeEditor\CodeEditorRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $brief = CodeEditorBrief::get();
        if (DB::table('lab_tests')->where('slug', $brief['slug'])->exists()) {
            return;
        }
        $tests = new LabTests;
        $draft = $tests->draft(new TestSpec(lab: TestSpec::LAB_SITES, title: $brief['title'], brief: $brief['brief'], structural: $brief['structural'], semantic: $brief['semantic'], kind: CodeEditorRunner::KIND), 'fancy');
        DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $brief['slug']]);
        (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => CodeEditorRunner::REFERENCE]]);
        $tests->requestApproval($draft['id']);
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->where('slug', CodeEditorRunner::REFERENCE)->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};

