<?php

declare(strict_types=1);

use App\Lab\GitAdapter\GitAdapterBriefs;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Keep approved v1 evidence; request an audited GitHub-only rate-limit revision. */
return new class extends Migration
{
    private const LEGACY_MAPPING = '- error-mapping: 401 and 403 are `auth`, 404 is `not_found`, 422 is `invalid_argument` and a 429 is `rate_limited`, each carried as the fancy-git error code (GitError.code in TypeScript, GitException::errorCode in PHP).';

    public function up(): void
    {
        DB::transaction(function (): void {
            $tests = new LabTests;
            $brief = GitAdapterBriefs::find('git-adapter-github-v1');
            $current = $tests->findBySlug($brief['slug']);
            if ($current === null) {
                throw new RuntimeException('The GitHub adapter test is missing; review the lab state before amending.');
            }
            // Fresh databases already draft the new words in the initial migration.
            if ($current['structural'] === $brief['structural']) {
                return;
            }
            $mapping = array_values(array_filter(explode("\n", $brief['structural']), static fn (string $line): bool => str_starts_with($line, '- error-mapping:')));
            if (count($mapping) !== 1 || $current['structural'] !== str_replace($mapping[0], self::LEGACY_MAPPING, $brief['structural'])) {
                throw new RuntimeException('The GitHub test has different authored expectations; review them before amending.');
            }
            $old = LabTests::specOf($current);
            $spec = new TestSpec(
                lab: $old->lab, title: $old->title, brief: $old->brief, structural: $brief['structural'], semantic: $old->semantic,
                kind: $old->kind, mustUseKinds: $old->mustUseKinds, expectsPause: $old->expectsPause,
                referenceIds: $old->referenceIds, input: $old->input,
            );
            $revised = $tests->amend($current['id'], $spec,
                'GitHub primary and secondary rate limits can return 403: distinguish rate_limited from a plain permission/auth refusal. Approved in the recorded maintainer review.');
            $tests->requestApproval($revised['id']);
        });
    }

    public function down(): void
    {
        // Retain the authored revisions and their audit history.
    }
};
