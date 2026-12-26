<?php

declare(strict_types=1);

use App\Lab\Sign\SignBriefs;
use App\Lab\Sign\SignRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-18: sign-quote-v1 also asks for changes once before signing (fancy-sign
| 0.3.0, fancy-sign-ui 0.2.0) and checks the envelope stays open, so the words
| say so.
|
| An AUDITED amendment (LabTests::amend, lab_test_amendments) into a new DRAFT
| revision, with the reason in database/data/sign_briefs.php. Approval is
| REQUESTED and NOT given here: an agent approves the zero-paid revision with
| `lab:agent-approve` under q_0c6611d8, so the audit names who and why.
|
| Idempotent: when the test under the slug already holds the amended words, or has
| never been run (a fresh database), it does nothing. Adds and updates rows only.
*/
return new class extends Migration
{
    private const SLUG = 'sign-quote-v1';

    public function up(): void
    {
        $tests = new LabTests;
        $current = $tests->findBySlug(self::SLUG);
        if ($current === null || ! DB::table('lab_runs')->where('test_id', $current['id'])->exists()) {
            return;
        }

        $b = SignBriefs::find(self::SLUG);
        $a = $b['amendment_request_changes'];
        $spec = new TestSpec(lab: TestSpec::LAB_SITES, title: $b['title'], brief: $a['brief'], structural: $a['structural'], semantic: $b['semantic'], kind: SignRunner::KIND);
        if ($current['digest'] === $spec->digest() && $current['brief'] === $a['brief']) {
            return;
        }
        if ($current['status'] !== LabTests::STATUS_APPROVED) {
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
