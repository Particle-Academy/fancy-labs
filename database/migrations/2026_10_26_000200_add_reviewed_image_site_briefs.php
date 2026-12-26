<?php

declare(strict_types=1);

use App\Lab\Sites\SiteBriefImages;
use App\Lab\Tests\LabTests;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Claude1543 approved the image-version words and all48 supplied illustrations. */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $tests = new LabTests;
            foreach (SiteBriefImages::briefs() as $brief) {
                $spec = SiteBriefImages::spec($brief);
                $existing = $tests->findBySlug($brief['slug']);
                if ($existing !== null) {
                    if ($existing['status'] !== 'approved' || $existing['digest'] !== $spec->digest()) {
                        throw new RuntimeException('The image-version brief already exists with different approved words.');
                    }

                    continue;
                }
                $draft = $tests->draft($spec, 'builtin-images-v1');
                DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $brief['slug']]);
                $tests->requestApproval($draft['id']);
                $tests->approve($draft['id']);
            }
        });
    }

    public function down(): void
    {
        // Approved words and their runs are evidence; a rollback never deletes
        // them or their immutable assets. A new image corpus is another version.
    }
};
