<?php

declare(strict_types=1);

use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nine wider document briefs (database/data/doc_briefs.php), as approved
 * built-ins with a slug and a starter lane.
 *
 * Through LabTests rather than raw rows, so the digest, the lane and the
 * approval timestamps are the ones any authored test gets. The owner's ruling
 * for the documents work is that the agent approves the lab's tests.
 */
return new class extends Migration
{
    public function up(): void
    {
        $tests = new LabTests;

        foreach (require database_path('data/doc_briefs.php') as $b) {
            if (DB::table('lab_tests')->where('slug', $b['slug'])->exists()) {
                continue;
            }

            $draft = $tests->draft(new TestSpec(
                lab: 'documents',
                title: $b['title'],
                brief: $b['brief'],
                structural: $b['structural'],
                semantic: $b['semantic'],
                kind: $b['kind'],
            ), 'builtin');

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            $tests->requestApproval($draft['id']);
            $tests->approve($draft['id']);
        }
    }

    public function down(): void
    {
        $slugs = array_column(require database_path('data/doc_briefs.php'), 'slug');

        foreach (DB::table('lab_tests')->whereIn('slug', $slugs)->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
