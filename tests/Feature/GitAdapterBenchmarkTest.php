<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\GitAdapter\GitAdapterBriefs;
use App\Lab\GitAdapter\GitAdapterChecks;
use App\Lab\GitAdapter\GitAdapterFixture;
use App\Lab\GitAdapter\GitAdapterHost;
use App\Lab\GitAdapter\GitAdapterPackages;
use App\Lab\GitAdapter\GitAdapterRunner;
use App\Lab\GitAdapter\GitAdapterScenarios;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use App\Lab\Verdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * `git-adapter`: the fancy-git provider adapters, each provider's TypeScript
 * and PHP twins driven through the same scenarios (lanes/git-adapter/scenarios.json)
 * against the lab's own fake provider server, judged by GitAdapterChecks.
 *
 * The runs under tests/Fixtures/git-adapter are REAL captures
 * (GitAdapterRunner::capture): `good` at each provider's candidate commits
 * (fancy-git-github-js 3818d19, -php f980b3a; fancy-git-gitlab-js 3663516,
 * -php d767e31; fancy-git-bitbucket-js 660882e, -php 89c1834), and one per
 * deliberately broken adapter: a copy of a candidate's installed code with ONE
 * patch (named in the fixture's `sabotage`).
 *
 * The candidates do not pass: what each good run fails is pinned below, finding
 * by finding, so a fix shows up as a change here rather than being lost in a
 * red that was red anyway. Discrimination is measured the same way: a broken
 * adapter must ADD exactly its own findings (check, twin, scenario) to its good
 * run and remove none, which holds even where the good twin already fails that
 * check for another reason. Every check also has a mutant of a good run that
 * adds exactly what it names.
 *
 * The run itself is the benchmark (`lab:run git-adapter-<provider>-v1 --review-policy=checks`).
 */
final class GitAdapterBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    /**
     * What each provider's REAL good run fails, as check:twin:scenario. Every
     * line is a defect in a candidate, not in the lab: see the report each
     * capture's evaluate() prints.
     *
     * @var array<string, list<string>>
     */
    private const GOOD_FINDINGS = [
        // GitLab: repository() in PHP drops the ref's baseUrl (HostedRepository
        // extends ProviderRepositoryRef; the TypeScript twin keeps it), and
        // neither twin retries a transient 503 on a GET.
        'gitlab' => [
            'base-url-routing:php:baseurl-trailing-slashes',
            'cross-twin-parity:both:baseurl-trailing-slashes',
            'cross-twin-parity:both:repository',
            'retry-semantics:js:get-503-once',
            'retry-semantics:php:get-503-once',
            'verdicts:php:repository',
        ],
        // GitHub: TypeScript ignores a Link header over its 8 KB cap and ends the
        // walk silently, and throws GitHubApiError with no fancy-git code. PHP
        // (knplabs) has no pagination at all, no fancy-git codes, no retry, no
        // `check` API (checks() throws), drops commit statuses' twin, drops
        // baseUrl, and refuses createReview without a body before sending it.
        'github' => [
            'base-url-routing:php:baseurl-trailing-slashes',
            'cross-twin-parity:both:baseurl-trailing-slashes',
            'cross-twin-parity:both:checks',
            'cross-twin-parity:both:error-422',
            'cross-twin-parity:both:get-503-once',
            'cross-twin-parity:both:issues-walk',
            'cross-twin-parity:both:repository',
            'cross-twin-parity:both:reviews-walk',
            'error-mapping:js:error-401',
            'error-mapping:js:error-403',
            'error-mapping:js:error-404',
            'error-mapping:js:error-422',
            'error-mapping:php:error-401',
            'error-mapping:php:error-403',
            'error-mapping:php:error-404',
            'error-mapping:php:error-422',
            'no-silent-truncation:js:link-100k',
            'no-silent-truncation:js:link-over-cap',
            'no-silent-truncation:php:link-100k',
            'no-silent-truncation:php:link-over-cap',
            'pagination-completeness:php:issues-walk',
            'pagination-completeness:php:reviews-walk',
            'retry-semantics:js:rate-limit-long',
            'retry-semantics:php:get-503-once',
            'retry-semantics:php:rate-limit-long',
            'verdicts:php:checks',
            'verdicts:php:repository',
        ],
        // Bitbucket: no fancy-git codes in either twin (a plain Error, Guzzle's
        // exceptions), no retry, the TypeScript twin strips only ONE trailing
        // slash, and the PHP twin returns the whole `next` query string as the
        // cursor, so its walk stops after two pages.
        'bitbucket' => [
            'base-url-routing:js:baseurl-trailing-slashes',
            'cross-twin-parity:both:baseurl-trailing-slashes',
            'cross-twin-parity:both:reviews-walk',
            'error-mapping:js:error-401',
            'error-mapping:js:error-403',
            'error-mapping:js:error-404',
            'error-mapping:js:error-422',
            'error-mapping:php:error-401',
            'error-mapping:php:error-403',
            'error-mapping:php:error-404',
            'error-mapping:php:error-422',
            'pagination-completeness:php:reviews-walk',
            'retry-semantics:js:get-503-once',
            'retry-semantics:js:rate-limit-long',
            'retry-semantics:php:get-503-once',
            'retry-semantics:php:rate-limit-long',
        ],
    ];

    // ------------------------------------------------------------- the checks

    /** @return array<string, array{0:string}> */
    public static function providers(): array
    {
        return ['github' => ['github'], 'gitlab' => ['gitlab'], 'bitbucket' => ['bitbucket']];
    }

    #[DataProvider('providers')]
    public function test_each_real_good_run_fails_exactly_its_pinned_findings(string $provider): void
    {
        $out = GitAdapterChecks::evaluate($this->real($provider, 'good'), $provider);

        $this->assertSame(self::GOOD_FINDINGS[$provider], $this->keys($out));
        $this->assertSame(GitAdapterChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame([], array_values(array_filter($out['failures'], static fn (array $f): bool => $f['check'] === 'capture')));
    }

    #[DataProvider('providers')]
    public function test_each_good_run_is_a_real_capture_of_both_twins(string $provider): void
    {
        $run = $this->real($provider, 'good');
        // These are unchanged historical captures, not observations of v2 cases.
        $ids = array_column(GitAdapterScenarios::all($provider, $run['scenario_version'] ?? 1), 'id');

        $this->assertSame('none', $run['sabotage']);
        $this->assertSame($provider, $run['provider']);
        $this->assertMatchesRegularExpression('#^https://127\.0\.0\.1:\d+$#', $run['origin']);
        foreach (GitAdapterChecks::TWINS as $twin) {
            $this->assertSame($ids, array_keys($run['twins'][$twin]['results']), $twin);
            $this->assertSame([], $run['twins'][$twin]['errors'], $twin);
            // A PHP candidate is a path repository required as dev-main (aliased to
            // its release); its commit is credited from lab-candidates.json by UsedPackages.
            $this->assertMatchesRegularExpression($twin === 'js' ? '/^0\.\d+\.\d+/' : '/^dev-main$/', (string) $run['twins'][$twin]['versions'][GitAdapterChecks::PACKAGE[$provider][$twin]], $twin);
        }
        // The server saw both twins, scenario by scenario.
        $this->assertSame(['js', 'php'], array_values(array_unique(array_column($run['requests'], 'twin'))));
    }

    public function test_the_hostile_inputs_finish_inside_the_bound_on_every_good_twin(): void
    {
        foreach (['github', 'gitlab', 'bitbucket'] as $provider) {
            $out = GitAdapterChecks::evaluate($this->real($provider, 'good'), $provider);
            $this->assertTrue($this->step($out, 'redos-time-bounds')['pass'], $provider);
        }
    }

    public function test_a_check_with_no_scenario_for_a_provider_is_not_applicable_rather_than_failed(): void
    {
        // Bitbucket paginates by a body URL: there is no Link scenario to truncate.
        $step = $this->step(GitAdapterChecks::evaluate($this->real('bitbucket', 'good'), 'bitbucket'), 'no-silent-truncation');

        $this->assertTrue($step['pass']);
        $this->assertStringStartsWith('not applicable to bitbucket', $step['text']);
    }

    /** @return array<string, array{0:string, 1:string, 2:list<string>}> */
    public static function brokenAdapters(): array
    {
        return [
            // 0.3.0 / 0.3.1's /<([^>]*)>((?:\s*;\s*[^;,]+)*)/g and no cap: 100,000 '<'
            // took 5.6 s, the hostile page came back as the last one, and the
            // padded Link was followed. Only the time bound and the truncation
            // check can tell; the PHP twin still refuses both, so parity breaks.
            'the old quadratic Link pattern (gitlab js)' => ['gitlab', 'gitlab-js-old-regex', [
                'cross-twin-parity:both:link-100k', 'cross-twin-parity:both:link-over-cap',
                'no-silent-truncation:js:link-100k', 'no-silent-truncation:js:link-over-cap', 'redos-time-bounds:js:link-100k']],
            // An over-cap Link ignored instead of refused: the walk ends on page 1.
            'an over-cap Link ignored (gitlab php)' => ['gitlab', 'gitlab-php-silent-truncation', [
                'cross-twin-parity:both:link-100k', 'cross-twin-parity:both:link-over-cap',
                'no-silent-truncation:php:link-100k', 'no-silent-truncation:php:link-over-cap']],
            // A next page guessed from a full page: the exactly-full last page asks
            // for a fourth. On the hostile pages it walks the catch-all route to
            // the walk's page limit, which changes those answers too.
            'pagination by page length (github js)' => ['github', 'github-js-length-guess', [
                'cross-twin-parity:both:link-100k', 'cross-twin-parity:both:link-over-cap', 'pagination-completeness:js:reviews-walk']],
            // A POST replayed on a 502: the second POST gets 201, so the caller sees
            // success and the host holds two pull requests.
            'a replayed POST (github js)' => ['github', 'github-js-post-replay', [
                'cross-twin-parity:both:post-502', 'retry-semantics:js:post-502']],
            // The /\/+$/ strip the fix replaced: 100,000 slashes not at the end took 7.3 s.
            'the old trailing-slash pattern (github js)' => ['github', 'github-js-old-baseurl-regex', [
                'redos-time-bounds:js:baseurl-slash-run']],
        ];
    }

    /** @param list<string> $added */
    #[DataProvider('brokenAdapters')]
    public function test_a_deliberately_broken_adapter_adds_exactly_its_findings(string $provider, string $sabotage, array $added): void
    {
        $run = $this->real($provider, $sabotage);
        $this->assertSame($sabotage, $run['sabotage'], 'a broken-adapter fixture names its patch');

        $broken = $this->keys(GitAdapterChecks::evaluate($run, $provider));
        $this->assertSame($added, array_values(array_diff($broken, self::GOOD_FINDINGS[$provider])));
        $this->assertSame([], array_values(array_diff(self::GOOD_FINDINGS[$provider], $broken)), 'a broken adapter fixes nothing');
    }

    /**
     * Each mutant changes one fact of the real GitLab good run (the closest to
     * passing) and must add exactly the findings named. Where a fact belongs to
     * both twins the mutant changes both, so parity stays out of it.
     *
     * @return array<string, array{0:list<string>, 1:callable}>
     */
    public static function mutants(): array
    {
        $both = static function (array &$r, string $id, callable $edit): void {
            foreach (GitAdapterChecks::TWINS as $t) {
                $edit($r['twins'][$t]['results'][$id]);
            }
        };

        return [
            'a value off the contract' => [['verdicts:js:get-review', 'verdicts:php:get-review'], static function (array &$r) use ($both): void {
                $both($r, 'get-review', static function (array &$x): void {
                    $x['value']['state'] = 'merged';
                });
            }],
            'a last page that still has a next cursor' => [['pagination-completeness:js:reviews-walk', 'pagination-completeness:php:reviews-walk'], static function (array &$r) use ($both): void {
                $both($r, 'reviews-walk', static function (array &$x): void {
                    $x['value']['pages'][2]['nextCursor'] = '4';
                });
            }],
            'a walk that lost an item' => [['pagination-completeness:js:reviews-walk', 'pagination-completeness:php:reviews-walk'], static function (array &$r) use ($both): void {
                $both($r, 'reviews-walk', static function (array &$x): void {
                    array_pop($x['value']['items']);
                });
            }],
            'an over-cap Link answered as a complete list' => [['no-silent-truncation:js:link-over-cap', 'no-silent-truncation:php:link-over-cap'], static function (array &$r) use ($both): void {
                $both($r, 'link-over-cap', static function (array &$x): void {
                    $x = ['outcome' => 'ok', 'value' => [['id' => '301']], 'ms' => $x['ms']];
                });
            }],
            'a 404 without its fancy-git code' => [['error-mapping:js:error-404', 'error-mapping:php:error-404'], static function (array &$r) use ($both): void {
                $both($r, 'error-404', static function (array &$x): void {
                    $x['error']['code'] = 'unknown';
                });
            }],
            'a POST replayed' => [['retry-semantics:js:post-502', 'retry-semantics:php:post-502'], static function (array &$r): void {
                foreach (GitAdapterChecks::TWINS as $t) {
                    $r['requests'][] = ['kind' => 'request', 'twin' => $t, 'scenario' => 'post-502', 'method' => 'POST', 'path' => '/gitlab/api/v4/projects/group%2Fsub%2Fapp/merge_requests', 'outside' => false, 'route' => 1, 'status' => 201];
                }
            }],
            'a hostile input over the bound' => [['redos-time-bounds:js:link-100k'], static function (array &$r): void {
                $r['twins']['js']['results']['link-100k']['ms'] = 1501;
            }],
            'a request outside the API root' => [['base-url-routing:js:compare'], static function (array &$r): void {
                foreach ($r['requests'] as &$q) {
                    if ($q['twin'] === 'js' && $q['scenario'] === 'compare') {
                        $q['outside'] = true;
                        $q['path'] = '/api/v4/projects/group%2Fsub%2Fapp/repository/compare';
                    }
                }
            }],
            // Nothing else constrains how many requests a refused hostile page took.
            'twins that sent different requests' => [['cross-twin-parity:both:link-100k'], static function (array &$r): void {
                $r['requests'][] = ['kind' => 'request', 'twin' => 'php', 'scenario' => 'link-100k', 'method' => 'GET', 'path' => '/gitlab/api/v4/projects/group%2Fsub%2Fapp/pipelines', 'outside' => false, 'route' => 1, 'status' => 200];
            }],
            'twins that disagree on an error code' => [['cross-twin-parity:both:link-over-cap'], static function (array &$r): void {
                $r['twins']['php']['results']['link-over-cap']['error']['code'] = 'invalid_argument';
            }],
            'no adapter version recorded' => [['versions:js:-'], static function (array &$r): void {
                unset($r['twins']['js']['versions']['@particle-academy/fancy-git-gitlab']);
            }],
            'a scenario one twin never answered' => [['cross-twin-parity:both:compare', 'verdicts:php:compare'], static function (array &$r): void {
                unset($r['twins']['php']['results']['compare']);
            }],
        ];
    }

    /** @param list<string> $added */
    #[DataProvider('mutants')]
    public function test_each_mutant_adds_exactly_its_findings(array $added, callable $mutate): void
    {
        $run = $this->real('gitlab', 'good');
        $mutate($run);

        $this->assertSame($added, array_values(array_diff($this->keys(GitAdapterChecks::evaluate($run, 'gitlab')), self::GOOD_FINDINGS['gitlab'])));
    }

    public function test_every_check_is_failed_by_some_broken_adapter_or_mutant(): void
    {
        $seen = [];
        foreach ([...self::brokenAdapters(), ...array_map(static fn (array $m): array => ['', '', $m[0]], self::mutants())] as [, , $added]) {
            foreach ($added as $key) {
                $seen[explode(':', $key)[0]] = true;
            }
        }

        $this->assertSame(GitAdapterChecks::STEPS, array_values(array_intersect(GitAdapterChecks::STEPS, array_keys($seen))));
    }

    public function test_a_capture_error_fails_and_an_empty_run_passes_nothing_applicable(): void
    {
        $run = $this->real('gitlab', 'good');
        $run['errors'] = ['RuntimeException: boom'];
        $this->assertContains('capture', array_column(GitAdapterChecks::evaluate($run, 'gitlab')['failures'], 'check'));

        $out = GitAdapterChecks::evaluate([], 'gitlab');
        $this->assertSame([], array_column(array_filter($out['steps'], static fn (array $s): bool => $s['pass']), 'call'));
    }

    public function test_one_twin_alone_is_judged_without_parity(): void
    {
        $out = GitAdapterChecks::evaluate($this->real('gitlab', 'good'), 'gitlab', ['js']);

        $this->assertSame(['retry-semantics:js:get-503-once'], $this->keys($out));
        $this->assertStringStartsWith('not applicable', $this->step($out, 'cross-twin-parity')['text']);
    }

    // --------------------------------------------------- the scenario script

    public function test_every_scenario_is_owned_by_a_check_and_has_one_expectation(): void
    {
        $doc = GitAdapterScenarios::load();
        $this->assertSame(1500, $doc['bound_ms']);

        foreach (GitAdapterPackages::PROVIDERS as $provider) {
            $spec = GitAdapterScenarios::provider($provider);
            $ids = array_column($spec['scenarios'], 'id');
            $this->assertSame(array_values(array_unique($ids)), $ids, $provider);
            $this->assertStringStartsWith($spec['base_path'], $spec['api_prefix'], $provider);
            foreach ($spec['scenarios'] as $s) {
                $this->assertContains($s['check'], GitAdapterChecks::STEPS, "{$provider} {$s['id']}");
                $this->assertCount(1, array_intersect(array_keys($s['expect']), ['result', 'walk', 'error', 'any']), "{$provider} {$s['id']}");
                foreach ($s['routes'] as $route) {
                    $this->assertContains($route['method'], ['GET', 'POST'], "{$provider} {$s['id']}");
                    $this->assertStringStartsWith('/', $route['path'], "{$provider} {$s['id']}");
                }
            }
            // Every provider exercises every kind of failure the owner named.
            foreach (['error-401', 'error-403', 'error-404', 'error-422', 'rate-limit-long', 'get-503-once', 'post-502', 'baseurl-trailing-slashes', 'baseurl-slash-run', 'reviews-walk'] as $id) {
                $this->assertContains($id, $ids, "{$provider} has {$id}");
            }
        }
    }

    public function test_the_hostile_link_headers_are_the_sizes_the_brief_names(): void
    {
        foreach (['github', 'gitlab'] as $provider) {
            $byId = array_column(GitAdapterScenarios::all($provider), null, 'id');
            $hostile = $byId['link-100k']['routes'][0]['headers']['link'];
            $this->assertSame(['repeat' => '<', 'count' => 100000], $hostile, $provider);
            $padded = $byId['link-over-cap']['routes'][0]['headers']['link'];
            $this->assertGreaterThan(8 * 1024, $padded[1]['count'], $provider);
            $this->assertStringContainsString('rel="next"', $padded[2], $provider);
            // The walk's last page is EXACTLY full: a length guess asks for one more.
            $this->assertSame(2, $byId['reviews-walk']['args']['limit']);
        }
    }

    // -------------------------------------------------- candidates and hosts

    public function test_the_lab_knows_where_each_package_goes(): void
    {
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-git-gitlab', 'repo' => 'fancy-git-gitlab-js'],
            (new CandidateInstaller)->resolve('fancy-git-gitlab-js'));
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-git-gitlab', 'repo' => 'fancy-git-gitlab-php'],
            (new CandidateInstaller)->resolve('fancy-git-gitlab-php'));
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-git', 'repo' => 'fancy-git-php'],
            (new CandidateInstaller)->resolve('fancy-git-php'));
        $this->assertCount(8, GitAdapterPackages::all());
        // npm candidates are packed for the provider's own fixture, never installed into the lab.
        foreach (GitAdapterPackages::all() as $p) {
            $this->assertSame($p['ecosystem'] === 'npm' ? 'fixture' : 'host', $p['target']);
        }
        $this->assertSame(['fancy-git-github-php', 'fancy-git-php'], GitAdapterPackages::reposFor('github', 'host'));
        $this->assertSame(['fancy-git-bitbucket-js', 'fancy-git-js'], GitAdapterPackages::reposFor('bitbucket', 'fixture'));
        $this->assertSame(['fancy-git-gitlab-js', 'fancy-git-gitlab-php'], GitAdapterRunner::mustLoad('gitlab'));
    }

    public function test_the_host_and_fixture_refuse_without_the_candidate_and_key_on_its_commit(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);

        foreach ([new GitAdapterHost('gitlab', $root), new GitAdapterFixture('gitlab', $root)] as $built) {
            try {
                $built->ensure();
                $this->fail($built::class.' built with no candidate');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('lab:install-candidate fancy-git-gitlab-', $e->getMessage());
            }
        }

        $state = static fn (string $commit): string => (string) json_encode([
            'fancy-git-gitlab-php' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-git-gitlab', 'kind' => 'host-path', 'path' => $root.'/tree', 'commit' => $commit, 'version' => '0.3.0'],
            // Another provider's candidate is not this host's business.
            'fancy-git-github-php' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-git-github', 'kind' => 'host-path', 'path' => $root.'/gh', 'commit' => $commit, 'version' => '0.3.1'],
        ]);
        File::put($root.'/lab-candidates.json', $state(str_repeat('a', 40)));
        $host = new GitAdapterHost('gitlab', $root);
        $this->assertSame(['fancy-git-gitlab-php'], array_keys($host->labCandidatesRecord()));
        $a = $host->key();
        File::put($root.'/lab-candidates.json', $state(str_repeat('b', 40)));
        $this->assertNotSame($a, (new GitAdapterHost('gitlab', $root))->key());
        $this->assertStringStartsWith('gitlab-', $a);

        $this->expectException(RuntimeException::class);
        new GitAdapterHost('sourceforge', $root);
    }

    public function test_the_runner_refuses_without_the_candidates(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json', 'lab.git_adapter.root' => $root]);
        [$laneId, $test] = $this->lane('git-adapter-gitlab-v1', ['runtime' => 'php', 'builder' => 'reference', 'reference' => GitAdapterRunner::REFERENCE], 'checks');

        $report = (new GitAdapterRunner(new GitAdapterHost('gitlab', $root), new GitAdapterFixture('gitlab', $root)))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('lab:install-candidate fancy-git-gitlab-php', $report->structural->reasoning);
    }

    // ------------------------------------------------------------------ wiring

    public function test_one_zero_paid_test_per_provider_awaits_approval_and_an_agent_may_approve_it(): void
    {
        $this->assertContains('git-adapter', TestSpec::SITE_KINDS);
        $this->assertArrayHasKey(GitAdapterRunner::REFERENCE, LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);
        $this->assertContains(GitAdapterRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);
        $this->assertContains(GitAdapterRunner::KIND, RunLaneJob::SELF_CREDITING_NPM);
        $this->assertSame(['github', 'gitlab', 'bitbucket'], array_column(GitAdapterBriefs::all(), 'provider'));

        foreach (GitAdapterBriefs::all() as $brief) {
            $test = (new LabTests)->findBySlug($brief['slug']);
            $this->assertNotNull($test, $brief['slug']);
            $this->assertSame([TestSpec::LAB_SITES, 'git-adapter', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
            // The structural text names every check, in order.
            preg_match_all('/^- ([a-z-]+):/m', $brief['structural'], $named);
            $this->assertSame(GitAdapterChecks::STEPS, $named[1], $brief['slug']);
            $lanes = (new TestLanes)->forTest($test['id']);
            $this->assertCount(1, $lanes);
            $this->assertSame(['php', 'reference', null, GitAdapterRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        }

        $test = (new LabTests)->findBySlug('git-adapter-gitlab-v1');
        $this->assertSame('approved', (new LabTests)->approveAsAgent($test['id'], 'claude fancy', 'releases fancy-git-gitlab')['status']);
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_starts(): void
    {
        [$laneId, $test] = $this->lane('git-adapter-github-v1', ['runtime' => 'php', 'builder' => 'reference', 'reference' => GitAdapterRunner::REFERENCE], 'model');
        $report = (new GitAdapterRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('git-adapter', $report->toArray()['kind']);

        [$laneId, $test] = $this->lane('git-adapter-github-v1', ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new GitAdapterRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);
    }

    public function test_a_git_adapter_lane_is_not_credited_with_the_prism_browser(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'git-adapter']);

        $this->assertNotContains('prism-browser', array_column($used, 'repo'));
    }

    public function test_the_run_page_shows_a_git_adapter_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId] = $this->lane('git-adapter-bitbucket-v1', ['runtime' => 'php', 'builder' => 'reference', 'reference' => GitAdapterRunner::REFERENCE], 'checks');
        $report = new KitSiteReport(LabTest::fromRow((new LabTests)->findBySlug('git-adapter-bitbucket-v1')), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'verdicts', 'by' => 'lab', 'pass' => true, 'problems' => [], 'text' => 'ok']]], [], 'git-adapter');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        foreach (GitAdapterRunner::FILES as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }

        try {
            $listing = KitRunArtifacts::dir($laneId)->listing();
            $this->assertSame([], $listing['unclassified']);
            $this->assertCount(count(GitAdapterRunner::FILES), $listing['files']);

            $data = KitRunArtifacts::forLane($laneId);
            $this->assertSame('git-adapter', $data['kind']);
            $this->assertSame('verdicts', $data['steps'][0]['call']);
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('app/Lab/GitAdapter', CliSurfaces::WRITERS);
        $this->assertContains('lanes/git-adapter', CliSurfaces::WRITERS);
    }

    // ----------------------------------------------------------------- helpers

    /** @return list<string> sorted check:twin:scenario */
    private function keys(array $out): array
    {
        $keys = array_values(array_unique(array_map(static fn (array $f): string => $f['check'].':'.$f['twin'].':'.($f['scenario'] ?? '-'), $out['findings'])));
        sort($keys);

        return $keys;
    }

    /** @return array<string,mixed> */
    private function real(string $provider, string $name): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/git-adapter/run-{$provider}-{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed> */
    private function step(array $out, string $call): array
    {
        foreach ($out['steps'] as $step) {
            if ($step['call'] === $call) {
                return $step;
            }
        }
        $this->fail("no step {$call}");
    }

    /** @return array{0:int, 1:LabTest} */
    private function lane(string $slug, array $config, string $policy): array
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug($slug);
        if ($row['status'] !== 'approved') {
            (new LabTests)->approveAsAgent($row['id'], 'test', 'lane helper');
            $row = (new LabTests)->findBySlug($slug);
        }
        $run = (new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function hostThatMustNotBuild(): GitAdapterHost
    {
        return new class('github') extends GitAdapterHost
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The host must not be prepared for a refused lane.');
            }
        };
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/git-adapter-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
