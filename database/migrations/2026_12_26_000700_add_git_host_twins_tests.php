<?php

declare(strict_types=1);

use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The git provider adapters join the language twins: one test each, awaiting its own approval. */
return new class extends Migration
{
    private const FAMILIES = ['git-github', 'git-gitlab', 'git-bitbucket'];

    public function up(): void
    {
        $tests = new LabTests;
        foreach (require database_path('data/language_twins_briefs.php') as $brief) {
            if (! in_array($brief['family'], self::FAMILIES, true) || DB::table('lab_tests')->where('slug', $brief['slug'])->exists()) {
                continue;
            }
            $test = $tests->draft(new TestSpec(lab: 'sites', title: $brief['title'], brief: $brief['brief'],
                structural: $brief['structural'], semantic: $brief['semantic'], kind: 'language-twins'), 'fancy');
            DB::table('lab_tests')->where('id', $test['id'])->update(['slug' => $brief['slug']]);
            (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'language-twins-v1']]);
            $tests->requestApproval($test['id']);
        }
    }

    public function down(): void
    {
        $tests = new LabTests;
        foreach (require database_path('data/language_twins_briefs.php') as $brief) {
            $test = in_array($brief['family'], self::FAMILIES, true) ? $tests->findBySlug($brief['slug']) : null;
            if ($test !== null) {
                $tests->delete((int) $test['id']);
            }
        }
    }
};
