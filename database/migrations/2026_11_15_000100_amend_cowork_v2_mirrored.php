<?php

declare(strict_types=1);

use App\Lab\Cowork\CoworkBriefs;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use App\Support\LegacyMigrationIdentity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-15: mirrored's co-work bug report, as named checks on cowork-laravel-v2.
|
| An AUDITED amendment (LabTests::amend, lab_test_amendments) into a new DRAFT
| revision, with the reason in database/data/cowork_briefs.php. Approval is
| REQUESTED and NOT given here: approving a test is a person's decision, so the
| draft waits at awaiting_approval. Until then the `cowork` benchmark names the
| draft (amend carries membership), so certification on it waits too.
|
| Idempotent: when the test under the slug already holds the amended words, or has
| never been run (a fresh database), it does nothing. Adds and updates rows only.
*/
return new class extends Migration
{
    private const SLUG = 'cowork-laravel-v2';

    public function up(): void
    {
        if (LegacyMigrationIdentity::applied('0f8dfe5dd8a8d674d19adc3964431cf449a155d88c45245ba3f79a8f79429076')) {
            return;
        }

        $tests = new LabTests;
        $current = $tests->findBySlug(self::SLUG);
        if ($current === null) {
            return;
        }

        // Only a revision in use is amended. A fresh database (a new install, the test
        // suite) has never run it, so it keeps the approved words and nothing is drafted
        // there; the amendment is a decision about the live lab's test, which a person approves.
        if (! DB::table('lab_runs')->where('test_id', $current['id'])->exists()) {
            return;
        }

        $b = CoworkBriefs::find(self::SLUG);
        $a = $b['amendment'];
        $spec = new TestSpec(lab: TestSpec::LAB_SITES, title: $b['title'], brief: $a['brief'], structural: $a['structural'], semantic: $b['semantic'], kind: 'cowork');
        if ($current['digest'] === $spec->digest() && $current['brief'] === $a['brief']) {
            return;
        }

        $new = $tests->amend((int) $current['id'], $spec, $a['reason']);
        $tests->requestApproval((int) $new['id']);
    }

    public function down(): void
    {
        // An amendment is audited and is not undone silently; the superseded revision keeps the old words.
    }
};
