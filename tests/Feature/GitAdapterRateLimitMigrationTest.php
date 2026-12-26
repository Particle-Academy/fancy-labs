<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\Benchmarks;
use App\Lab\GitAdapter\GitAdapterBriefs;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class GitAdapterRateLimitMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const LEGACY = '- error-mapping: 401 and 403 are `auth`, 404 is `not_found`, 422 is `invalid_argument` and a 429 is `rate_limited`, each carried as the fancy-git error code (GitError.code in TypeScript, GitException::errorCode in PHP).';

    public function test_approved_github_words_are_kept_and_only_its_revision_is_requested_and_audited(): void
    {
        $tests = new LabTests;
        $original = $this->approvedLegacy();
        $others = $this->otherTests();
        $beforeAmendments = DB::table('lab_test_amendments')->count();
        $lanes = $this->laneSpecs($original['id']);
        $migration = $this->migration();

        $migration->up();

        $current = $tests->findBySlug('git-adapter-github-v1');
        $retired = $tests->find($original['id']);
        $this->assertNotSame($original['id'], $current['id']);
        $this->assertSame($original['revision'] + 1, $current['revision']);
        $this->assertSame('superseded', $retired['status']);
        $this->assertSame($original['structural'], $retired['structural']);
        $this->assertSame($original['digest'], $retired['digest']);
        $this->assertSame('awaiting_approval', $current['status']);
        $this->assertNull($current['approved_by_agent']);
        $this->assertSame(0, DB::table('lab_test_approvals')->where('test_id', $current['id'])->count());
        $this->assertStringContainsString('x-ratelimit-remaining', $current['structural']);
        $this->assertSame(GitAdapterBriefs::find('git-adapter-github-v1')['structural'], $current['structural']);
        $this->assertSame($lanes, $this->laneSpecs($current['id']));
        $this->assertTrue($tests->isZeroPaid($current['id']));
        $this->assertSame([$current['id']], (new Benchmarks)->find('git-adapter-github')['tests']);
        $this->assertSame($others, $this->otherTests());
        $this->assertSame($beforeAmendments + 1, DB::table('lab_test_amendments')->count());
        $audit = DB::table('lab_test_amendments')->where('from_test_id', $original['id'])->sole();
        $this->assertSame($current['id'], $audit->to_test_id);
        $this->assertSame($original['digest'], $audit->from_digest);
        $this->assertSame($current['digest'], $audit->to_digest);
        $this->assertStringContainsString('403', $audit->reason);

        $migration->up();
        $this->assertSame($current['id'], $tests->findBySlug('git-adapter-github-v1')['id']);
        $this->assertSame($beforeAmendments + 1, DB::table('lab_test_amendments')->count());
        $migration->down();
        $this->assertSame($current['id'], $tests->findBySlug('git-adapter-github-v1')['id']);
        $this->assertSame($original['digest'], $tests->find($original['id'])['digest']);
    }

    public function test_unexpected_authored_criteria_refuse_without_rewriting_anything(): void
    {
        $original = $this->approvedLegacy("\n- An additional owner-authored requirement.");
        $before = DB::table('lab_tests')->orderBy('id')->get()->all();
        $amendments = DB::table('lab_test_amendments')->count();
        $migration = $this->migration();
        try {
            $migration->up();
            $this->fail('Different authored expectations must be reviewed, not overwritten.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('different authored expectations', $error->getMessage());
        }
        $this->assertEquals($before, DB::table('lab_tests')->orderBy('id')->get()->all());
        $this->assertSame($amendments, DB::table('lab_test_amendments')->count());
        $this->assertSame([$original['id']], (new Benchmarks)->find('git-adapter-github')['tests']);
    }

    public function test_fresh_database_already_using_the_new_words_needs_no_duplicate_revision(): void
    {
        $tests = new LabTests;
        $current = $tests->findBySlug('git-adapter-github-v1');
        $this->assertStringContainsString('x-ratelimit-remaining', $current['structural']);
        $count = DB::table('lab_tests')->count();
        $this->migration()->up();
        $this->assertSame($current, $tests->findBySlug('git-adapter-github-v1'));
        $this->assertSame($count, DB::table('lab_tests')->count());
    }

    private function approvedLegacy(string $extra = ''): array
    {
        $tests = new LabTests;
        $current = $tests->findBySlug('git-adapter-github-v1');
        $old = LabTests::specOf($current);
        $line = array_values(array_filter(explode("\n", $old->structural), static fn (string $line): bool => str_starts_with($line, '- error-mapping:')));
        $this->assertCount(1, $line);
        $spec = new TestSpec(
            lab: $old->lab, title: $old->title, brief: $old->brief, structural: str_replace($line[0], self::LEGACY, $old->structural).$extra, semantic: $old->semantic,
            kind: $old->kind, mustUseKinds: $old->mustUseKinds, expectsPause: $old->expectsPause, referenceIds: $old->referenceIds, input: $old->input,
        );
        // Owned SQLite fixture only: simulate the earlier approved words/digest.
        DB::table('lab_tests')->where('id', $current['id'])->update(['structural' => $spec->structural, 'digest' => $spec->digest()]);
        if ($current['status'] !== 'approved') {
            $tests->approveAsAgent($current['id'], 'pre-299 test fixture', 'Original zero-paid criteria');
        }
        (new Benchmarks)->save('git-adapter-github', 'GitHub', [$current['id']]);

        return $tests->find($current['id']);
    }

    private function otherTests(): array
    {
        return array_map(static fn (string $slug): array => (new LabTests)->findBySlug($slug), ['git-adapter-gitlab-v1', 'git-adapter-bitbucket-v1']);
    }

    private function laneSpecs(int $id): array
    {
        return DB::table('lab_test_lanes')->where('test_id', $id)->orderBy('position')->get(['runtime', 'builder', 'model', 'reference'])->map(static fn ($row): array => (array) $row)->all();
    }

    private function migration(): object
    {
        return require base_path('database/migrations/2026_11_19_000300_amend_github_rate_limits.php');
    }
}
