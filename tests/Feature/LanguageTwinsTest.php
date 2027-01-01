<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\LanguageTwins\TwinCases;
use App\Lab\LanguageTwins\TwinChecks;
use App\Lab\LanguageTwins\TwinGitWorkspace;
use App\Lab\LanguageTwins\TwinHost;
use App\Lab\LanguageTwins\TwinPackages;
use App\Lab\LanguageTwins\TwinProvenance;
use App\Lab\LanguageTwins\TwinRunner;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process as ChildProcess;
use Tests\Support\PythonSourceFixture;
use Tests\Support\ScopedGitFixture;
use Tests\TestCase;

/**
 * The language-twins kind around its judge (TwinChecksTest covers the judge):
 * the eight definitions, the ten candidates, the proof of which code ran, and
 * every way a lane refuses.
 */
final class LanguageTwinsTest extends TestCase
{
    use RefreshDatabase;

    private const SHA = 'cccccccccccccccccccccccccccccccccccccccc';

    private const NEXT = 'dddddddddddddddddddddddddddddddddddddddd';

    private const FAMILIES = ['x-files', 'mlm', 'seo', 'git', 'git-github', 'git-gitlab', 'git-bitbucket', 'formula'];

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/language-twins-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->root);
        File::put($this->root.'/state.json', '{}');
        config(['lab.certify.candidates' => $this->root.'/state.json', 'lab.language_twins.root' => $this->root.'/twins',
            'lab.kit_site.root' => $this->root.'/kit', 'lab.lanes.python_venv' => $this->root.'/shared-venv']);
    }

    protected function tearDown(): void
    {
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    // -------------------------------------------------------------- definitions

    public function test_there_is_one_test_per_family_each_awaiting_its_own_approval(): void
    {
        self::assertSame(self::FAMILIES, TwinPackages::families());
        self::assertContains('language-twins', TestSpec::SITE_KINDS);
        self::assertContains('language-twins-v1', LaneCatalog::ZERO_PAID_REFERENCES);
        foreach (self::FAMILIES as $family) {
            $test = DB::table('lab_tests')->where('slug', "language-twins-{$family}-v1")->sole();
            self::assertSame(['sites', 'language-twins', 'awaiting_approval'], [$test->lab, $test->kind, $test->status]);
            $lane = DB::table('lab_test_lanes')->where('test_id', $test->id)->sole();
            self::assertSame(['reference', 'language-twins-v1'], [$lane->builder, $lane->reference]);
        }
    }

    public function test_rerunning_the_migration_changes_nothing(): void
    {
        $read = static fn (): array => [DB::table('lab_tests')->orderBy('id')->get()->all(), DB::table('lab_test_lanes')->orderBy('id')->get()->all()];
        $before = $read();
        (require database_path('migrations/2026_12_23_000300_add_language_twins_tests.php'))->up();
        self::assertEquals($before, $read());
    }

    #[DataProvider('families')]
    public function test_each_fixture_is_valid_and_each_runtime_has_a_driver(string $family): void
    {
        $cases = TwinCases::load($family);
        self::assertSame(array_keys(TwinPackages::legs($family)), $cases->runtimes);
        self::assertGreaterThanOrEqual(18, count($cases->cases));
        foreach ($cases->runtimes as $runtime) {
            self::assertFileExists(TwinCases::dir($family).'/drive.'.['php' => 'php', 'node' => 'mjs', 'python' => 'py'][$runtime]);
            // A driver is never handed what is expected of it.
            foreach ($cases->asked($runtime) as $case) {
                self::assertSame([], array_diff(array_keys((array) $case), ['id', 'op', 'args']));
            }
        }
        foreach ($cases->cases as $id => $case) {
            foreach ($cases->runtimes as $runtime) {
                self::assertSame(in_array($runtime, $case['runtimes'], true), in_array($id, array_column($cases->asked($runtime), 'id'), true));
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function families(): array
    {
        return array_combine(self::FAMILIES, array_map(static fn (string $f): array => [$f], self::FAMILIES));
    }

    #[DataProvider('families')]
    public function test_the_plan_requires_the_targets_and_counts_the_originals_as_able_to_load(string $family): void
    {
        $test = (array) DB::table('lab_tests')->where('slug', "language-twins-{$family}-v1")->first();
        $assessment = (new BenchmarkCandidates)->assess($test);
        $targets = TwinPackages::targets($family);
        sort($targets);
        self::assertSame($targets, array_column($assessment['required'], 'repo'));
        self::assertSame($targets, $assessment['missing']);

        $lane = ['runtime' => 'php', 'builder' => 'reference', 'reference' => 'language-twins-v1'];
        foreach (TwinPackages::repos($family) as $repo) {
            self::assertTrue((new CoverageApplicability)->assess($repo, $test, [$lane])['can_load'], $repo);
        }
        self::assertFalse((new CoverageApplicability)->assess('react-fancy', $test, [$lane])['can_load']);
    }

    // --------------------------------------------------------------- candidates

    /** @return array<string, array{string, string}> */
    public static function targets(): array
    {
        return [
            'fancy-x-files-js' => ['fancy-x-files-js', 'fixture-tarball'],
            'fancy-x-files-py' => ['fancy-x-files-py', 'isolated-python'],
            'fancy-mlm-js' => ['fancy-mlm-js', 'fixture-tarball'],
            'fancy-mlm-py' => ['fancy-mlm-py', 'isolated-python'],
            'fancy-seo-js' => ['fancy-seo-js', 'fixture-tarball'],
            'fancy-git-py' => ['fancy-git-py', 'isolated-python'],
            'fancy-git-github-py' => ['fancy-git-github-py', 'isolated-python'],
            'fancy-git-gitlab-py' => ['fancy-git-gitlab-py', 'isolated-python'],
            'fancy-git-bitbucket-py' => ['fancy-git-bitbucket-py', 'isolated-python'],
            'fancy-formula' => ['fancy-formula', 'host-path'],
        ];
    }

    public function test_the_ten_targets_are_exactly_these(): void
    {
        self::assertEqualsCanonicalizing(array_keys(self::targets()), array_keys(TwinPackages::all()));
        self::assertNull(TwinPackages::find('fancy-x-files'), 'an original keeps the candidate store its own benchmark owns');
    }

    #[DataProvider('targets')]
    public function test_a_candidate_installs_counts_as_installed_and_restores(string $repo, string $kind): void
    {
        $family = TwinPackages::find($repo)['family'];
        $this->fakeInstall($repo, self::SHA);
        (new CandidateInstaller)->install($repo, self::SHA);
        $installer = new CandidateInstaller;
        $first = $installer->state()[$repo];
        self::assertSame([$kind, self::SHA], [$first['kind'], $first['commit']]);
        self::assertTrue(TwinPackages::installed($family, $repo, $installer->state()));

        $this->fakeInstall($repo, self::NEXT);
        $this->artisan('lab:install-candidate', ['package' => $repo, 'commit' => self::NEXT])->assertSuccessful();
        self::assertSame(self::NEXT, $installer->state()[$repo]['commit']);

        $this->artisan('lab:install-candidate', ['package' => $repo, '--restore' => true])->assertSuccessful();
        self::assertSame($first, $installer->state()[$repo]);
        $this->artisan('lab:install-candidate', ['package' => $repo, '--restore' => true])->assertSuccessful();
        self::assertArrayNotHasKey($repo, $installer->state());
        self::assertFalse(TwinPackages::installed($family, $repo, $installer->state()));
    }

    public function test_a_git_adapter_candidate_gets_the_released_core_it_depends_on_and_a_check_of_its_range(): void
    {
        $this->fakeInstall('fancy-git-github-py', self::SHA);
        $this->artisan('lab:install-candidate', ['package' => 'fancy-git-github-py', 'commit' => self::SHA])->assertSuccessful();
        $pip = static fn (string $package, string $flag): Closure => static fn (PendingProcess $process): bool => in_array('install', (array) $process->command, true)
            && in_array($flag, (array) $process->command, true) && last((array) $process->command) === $package;
        Process::assertRan($pip('fancy-git-core', '--no-deps'));
        Process::assertRan($pip('fancy-git-github', '--dry-run'));

        // A package with no such dependency installs nothing but itself.
        $this->fakeInstall('fancy-mlm-py', self::SHA);
        $this->artisan('lab:install-candidate', ['package' => 'fancy-mlm-py', 'commit' => self::SHA])->assertSuccessful();
        Process::assertDidntRun($pip('fancy-mlm', '--dry-run'));
    }

    public function test_the_formula_candidate_keeps_the_npm_package_of_the_same_commit(): void
    {
        $this->fakeInstall('fancy-formula', self::SHA);
        $this->artisan('lab:install-candidate', ['package' => 'fancy-formula', 'commit' => self::SHA])->assertSuccessful();
        $state = (new CandidateInstaller)->state();
        $entry = $state['fancy-formula'];
        self::assertSame('particle-academy/fancy-formula', $entry['name']);
        self::assertSame('@particle-academy/fancy-formula', $entry['npm']['name']);
        self::assertSame(self::SHA, TwinPackages::candidate('formula', 'node', $state)['commit']);

        $without = $state;
        unset($without['fancy-formula']['npm']);
        self::assertFalse(TwinPackages::installed('formula', 'fancy-formula', $without), 'half a candidate is not a candidate');

        // Its bytes are part of the record: swapping the tarball is noticed.
        TwinProvenance::assertCandidateUnchanged(['entry' => $entry, 'repo' => 'fancy-formula']);
        File::append($entry['npm']['tarball'], 'x');
        $this->refuses('no longer matches', static fn () => TwinProvenance::assertCandidateUnchanged(['entry' => $entry, 'repo' => 'fancy-formula']));
    }

    public function test_a_candidate_is_checked_out_with_the_commits_own_line_endings(): void
    {
        $seen = [];
        $this->fakeInstall('fancy-formula', self::SHA, static function (string $path) use (&$seen): void {
            $seen[] = file_get_contents($path.'/.git/info/attributes');
        });
        $this->artisan('lab:install-candidate', ['package' => 'fancy-formula', 'commit' => self::SHA])->assertSuccessful();
        self::assertSame(["* -text\n", "* -text\n"], $seen);

        // And that file beats a machine-wide core.autocrlf=true, in real git.
        $dir = $this->root.'/eol';
        File::ensureDirectoryExists($dir);
        $git = static function (string ...$args) use ($dir): void {
            (new ChildProcess(['git', '-c', 'core.autocrlf=true', '-c', 'core.safecrlf=false', '-c', 'user.name=t', '-c', 'user.email=t@example.com', ...$args], $dir))->mustRun();
        };
        $git('init', '--quiet');
        File::put($dir.'/a.txt', "one\ntwo\n");
        $git('add', 'a.txt');
        $git('commit', '--quiet', '-m', 'a');
        unlink($dir.'/a.txt');
        $git('checkout', '--', 'a.txt');
        self::assertSame("one\r\ntwo\r\n", file_get_contents($dir.'/a.txt'), 'the control: without the file, git rewrites the bytes');
        File::ensureDirectoryExists($dir.'/.git/info');
        File::put($dir.'/.git/info/attributes', $seen[0]);
        unlink($dir.'/a.txt');
        $git('checkout', '--', 'a.txt');
        self::assertSame("one\ntwo\n", file_get_contents($dir.'/a.txt'));
    }

    public function test_only_the_composer_source_tree_is_checked_out_with_links_as_files(): void
    {
        $this->fakeInstall('fancy-formula', self::SHA);
        $this->artisan('lab:install-candidate', ['package' => 'fancy-formula', 'commit' => self::SHA])->assertSuccessful();
        $checkout = static fn (string $directory, bool $linksAsFiles): Closure => static fn (PendingProcess $process): bool => in_array('checkout', (array) $process->command, true)
            && str_contains(str_replace(chr(92), '/', (string) $process->path), $directory)
            && in_array('core.symlinks=false', (array) $process->command, true) === $linksAsFiles;

        Process::assertRan($checkout('/composer/', true));
        Process::assertDidntRun($checkout('/composer/', false));
        // npm leaves a symlink out of a package and would pack the plain file.
        Process::assertRan($checkout('/src/', false));
        Process::assertDidntRun($checkout('/src/', true));
    }

    public function test_an_original_runs_at_its_release_until_its_own_candidate_is_installed(): void
    {
        $released = new TwinHost('x-files', 'php');
        self::assertNull($released->candidate());
        $dir = $released->dir();
        File::put($this->root.'/state.json', json_encode(['fancy-x-files' => ['ecosystem' => 'packagist', 'kind' => 'host-path',
            'name' => 'particle-academy/fancy-x-files', 'commit' => self::SHA, 'path' => $this->root.'/tree', 'version' => '0.4.0']]));
        self::assertSame(self::SHA, $released->candidate()['commit']);
        self::assertNotSame($dir, $released->dir(), 'a candidate never reuses the project that holds the release');
    }

    /** @return array<string, array<string,mixed>> the candidates of both fancy-git cores */
    private function cores(): array
    {
        return ['fancy-git-php' => ['ecosystem' => 'packagist', 'kind' => 'host-path', 'name' => 'particle-academy/fancy-git',
            'commit' => self::SHA, 'path' => $this->root.'/core', 'version' => '0.5.2'],
            'fancy-git-js' => ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => '@particle-academy/fancy-git',
                'commit' => self::NEXT, 'version' => '0.4.2', 'tarball' => $this->root.'/core.tgz', 'integrity' => 'sha512-core']];
    }

    #[DataProvider('adapters')]
    public function test_an_adapter_project_takes_the_core_candidate_when_one_is_installed(string $family): void
    {
        $dirs = [];
        foreach (['php', 'node'] as $runtime) {
            self::assertNull((new TwinHost($family, $runtime))->core());
            $dirs[$runtime] = (new TwinHost($family, $runtime))->dir();
        }
        File::put($this->root.'/state.json', json_encode($this->cores()));

        foreach (['php' => self::SHA, 'node' => self::NEXT] as $runtime => $commit) {
            $host = new TwinHost($family, $runtime);
            self::assertSame($commit, $host->core()['commit']);
            self::assertNull($host->candidate(), 'the core is not the adapter');
            self::assertNotSame($dirs[$runtime], $host->dir(), 'a core candidate never reuses the project that holds its release');
        }
        self::assertNull(TwinPackages::core($family, 'python', $this->cores()));
        self::assertNull(TwinPackages::core('git', 'php', $this->cores()), 'the core builds on no other package');
        self::assertNull(TwinPackages::core('mlm', 'php', $this->cores()));
    }

    public static function adapters(): array
    {
        return [['git-github'], ['git-gitlab'], ['git-bitbucket']];
    }

    public function test_both_projects_install_the_released_adapter_beside_the_core_candidate(): void
    {
        File::ensureDirectoryExists($this->root.'/build');
        $tmp = $this->root.'/build';
        $call = static fn (TwinHost $host, string $method, callable $step) => Closure::bind(
            fn () => $this->{$method}($tmp, array_values(array_filter([$this->candidate(), $this->core()])), $step), $host, TwinHost::class)();
        File::put($this->root.'/state.json', json_encode($this->cores()));

        $ran = [];
        $call(new TwinHost('git-github', 'php'), 'composer', function (string $name, array $command) use (&$ran): void {
            $ran[$name] = $command;
        });
        self::assertSame(['particle-academy/fancy-git-github', 'particle-academy/fancy-git:dev-main as 0.5.2'], array_slice($ran['require'], -2));
        self::assertSame('/core', substr(json_decode((string) end($ran['candidate repository']), true)['url'], -5));
        self::assertSame(['fancy-git-php' => self::SHA], array_map(static fn (array $r): string => $r['commit'],
            json_decode((string) file_get_contents($tmp.'/lab-candidates.json'), true)));

        $install = static fn (string $integrity): Closure => static function () use ($tmp, $integrity): void {
            File::ensureDirectoryExists($tmp.'/node_modules');
            File::put($tmp.'/node_modules/.package-lock.json', json_encode(['packages' => [
                'node_modules/@particle-academy/fancy-git' => ['integrity' => $integrity]]]));
        };
        $call(new TwinHost('git-github', 'node'), 'npm', $install('sha512-core'));
        self::assertSame(['@particle-academy/fancy-git-github' => 'latest', '@particle-academy/fancy-git' => 'file:'.str_replace('\\', '/', $this->root).'/core.tgz'],
            json_decode((string) file_get_contents($tmp.'/package.json'), true)['dependencies']);

        $this->refuses('fancy-git-js: node_modules holds integrity sha512-release', static fn () => $call(new TwinHost('git-github', 'node'), 'npm', $install('sha512-release')));
    }

    public function test_a_target_project_is_not_built_without_its_candidate(): void
    {
        $this->refuses('No fancy-seo-js candidate is installed', static fn () => (new TwinHost('seo', 'node'))->ensure());
    }

    // --------------------------------------------------------------- provenance

    /** @return array{project:string, candidate:array<string,mixed>, file:string} a PHP project holding exactly its candidate */
    private function phpProject(): array
    {
        $tree = $this->root.'/twins/candidates/tree';
        $installed = $this->root.'/project/vendor/particle-academy/fancy-formula';
        foreach ([$tree, $installed] as $at) {
            File::ensureDirectoryExists($at.'/src');
            File::put($at.'/src/Engine.php', "<?php // the engine\n");
        }
        $entry = ['ecosystem' => 'packagist', 'kind' => 'host-path', 'name' => 'particle-academy/fancy-formula', 'commit' => self::SHA, 'path' => $tree, 'version' => '0.2.0'];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/twins/candidates'))->snapshot($entry);

        return ['project' => $this->root.'/project', 'file' => $installed.'/src/Engine.php',
            'candidate' => ['repo' => 'fancy-formula', 'name' => $entry['name'], 'commit' => self::SHA, 'entry' => $entry, 'version' => '0.2.0', 'path' => $tree]];
    }

    public function test_php_files_that_are_the_candidates_are_proven(): void
    {
        ['project' => $project, 'candidate' => $candidate, 'file' => $file] = $this->phpProject();
        self::assertSame(['src/Engine.php' => hash_file('sha256', $file)],
            TwinProvenance::verify($project, 'particle-academy/fancy-formula', 'php', $candidate, [$file, __FILE__]));
    }

    public function test_code_that_is_not_the_candidate_commit_is_refused(): void
    {
        $name = 'particle-academy/fancy-formula';
        ['project' => $project, 'candidate' => $candidate, 'file' => $file] = $this->phpProject();
        $verify = static fn (string ...$loaded) => TwinProvenance::verify($project, $name, 'php', $candidate, array_values($loaded));

        $extra = dirname($file).'/Extra.php';
        File::put($extra, '<?php');
        $this->refuses('ran a src/Extra.php that is not the one in', static fn () => $verify($file, $extra));

        $elsewhere = $this->root.'/other/particle-academy/fancy-formula/src/Engine.php';
        File::ensureDirectoryExists(dirname($elsewhere));
        File::copy($file, $elsewhere);
        $this->refuses('loaded from outside its php project', static fn () => $verify($file, $elsewhere));

        $this->refuses('loaded no file of', static fn () => $verify(__FILE__));

        File::append($file, '// edited after the install');
        $this->refuses('ran a src/Engine.php that is not the one in', static fn () => $verify($file));

        // Editing the retained candidate to match does not help: its own bytes are recorded.
        File::copy($file, $candidate['path'].'/src/Engine.php');
        $this->refuses('no longer matches its recorded bytes', static fn () => $verify($file));
    }

    public function test_node_files_are_compared_with_the_packed_tarball(): void
    {
        $name = '@particle-academy/fancy-seo';
        $file = $this->root.'/node/node_modules/'.$name.'/dist/index.js';
        File::ensureDirectoryExists(dirname($file));
        File::put($file, "export const a = 1;\n");
        $tarball = $this->pack($name, ['dist/index.js' => "export const a = 1;\n"], '0.1.0', $this->root.'/twins/candidates');
        $entry = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => $name, 'commit' => self::SHA, 'version' => '0.1.0',
            'tarball' => $tarball, 'integrity' => 'sha512-'.base64_encode(hash_file('sha512', $tarball, true))];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/twins/candidates'))->snapshot($entry);
        $candidate = ['repo' => 'fancy-seo-js', 'name' => $name, 'commit' => self::SHA, 'entry' => $entry, 'tarball' => $tarball, 'integrity' => $entry['integrity']];

        // What V8 writes for that import, the path escaped the way a URL is.
        File::ensureDirectoryExists($this->root.'/v8');
        File::put($this->root.'/v8/coverage-1.json', json_encode(['result' => [['url' => 'node:fs'],
            ['url' => 'file:///'.ltrim(str_replace(['\\', '@'], ['/', '%40'], (string) realpath($file)), '/').'?v=1']]]));
        $loaded = TwinProvenance::nodeFiles($this->root.'/v8');
        self::assertCount(1, $loaded);

        self::assertSame(['dist/index.js'], array_keys(TwinProvenance::verify($this->root.'/node', $name, 'node', $candidate, $loaded)));
        File::put($file, "export const a = 2;\n");
        $this->refuses('ran a dist/index.js that is not the one in', fn () => TwinProvenance::verify($this->root.'/node', $name, 'node', $candidate, $loaded));
    }

    // ------------------------------------------------------------------ the lane

    public function test_a_runtime_that_cannot_start_fails_every_one_of_its_cases(): void
    {
        config(['lab.kit_site.php' => $this->root.'/no-such-php', 'lab.lanes.node' => $this->root.'/no-such-node']);
        File::ensureDirectoryExists($this->root.'/empty');
        $capture = (new TwinRunner)->capture('formula', ['php' => $this->root.'/empty', 'node' => $this->root.'/empty'], $this->root.'/run');
        $judged = TwinChecks::evaluate(TwinCases::load('formula'), $capture);

        self::assertNotSame([], $judged['failures']);
        self::assertSame([], array_filter(array_column($judged['steps'], 'pass')), 'no case may pass without its runtimes');
    }

    /** @return array<string, array{string}> */
    public static function harnesses(): array
    {
        return ['php' => ['php'], 'node' => ['node']];
    }

    #[DataProvider('harnesses')]
    public function test_a_harness_reports_an_undocumented_throw_as_unexpected(string $runtime): void
    {
        $dir = $this->root.'/harness';
        File::ensureDirectoryExists($dir.'/vendor/particle-academy');
        File::put($dir.'/vendor/autoload.php', '<?php');
        File::put($dir.'/consumer.mjs', 'export const load = (s) => import(s);');
        File::put($dir.'/input.json', '{"cases":[{"id":"a","op":"twice","args":{"n":1.5}},{"id":"b","op":"refuse","args":{}},{"id":"c","op":"break","args":{}},{"id":"d","op":"missing","args":{}}]}');
        File::put($dir.'/drive.php', <<<'PHP'
<?php return ['ops' => ['twice' => fn ($a) => $a->n * 2, 'refuse' => fn () => throw new DomainException('no'), 'break' => fn () => throw new TypeError('a bug')],
    'error' => fn ($e) => $e instanceof DomainException ? 'Refused' : null];
PHP);
        File::put($dir.'/drive.mjs', <<<'JS'
class Refused extends Error {}
export default () => ({ ops: { twice: (a) => a.n * 2, refuse() { throw new Refused('no'); }, break() { throw new TypeError('a bug'); } },
  error: (e) => (e instanceof Refused ? 'Refused' : null) });
JS);
        File::put($dir.'/job.json', json_encode(['project' => $dir, 'driver' => $dir.'/drive.'.['php' => 'php', 'node' => 'mjs'][$runtime], 'input' => $dir.'/input.json', 'out' => $dir.'/out.json']));
        $binary = $runtime === 'php' ? PHP_BINARY : (string) config('lab.lanes.node');
        (new ChildProcess([$binary, base_path('lanes/language-twins/harness.'.['php' => 'php', 'node' => 'mjs'][$runtime]), $dir.'/job.json']))->mustRun();

        $answers = json_decode((string) file_get_contents($dir.'/out.json'), true)['answers'];
        self::assertEquals(3, $answers[0]['ok']);
        self::assertSame('Refused', $answers[1]['error']);
        self::assertStringStartsWith('unexpected: TypeError', $answers[2]['error']);
        self::assertStringContainsString('no op missing', $answers[3]['error']);
    }

    public function test_a_lane_refuses_a_missing_candidate_another_reference_and_a_paid_review(): void
    {
        $test = (new LabTests)->find((int) DB::table('lab_tests')->where('slug', 'language-twins-mlm-v1')->value('id'));
        $spec = LabTest::fromRow($test);
        $lane = function (string $reference, string $policy) use ($test): int {
            $run = DB::table('lab_runs')->insertGetId(['test_id' => $test['id'], 'lab' => 'sites', 'digest' => $test['digest'], 'mode' => 'queue', 'lane_order' => '[]', 'review_policy' => $policy, 'state' => 'running', 'created_at' => now(), 'updated_at' => now()]);

            return DB::table('lab_lanes')->insertGetId(['run_id' => $run, 'position' => 1, 'runtime' => 'php', 'builder' => 'reference', 'reference' => $reference, 'status' => 'running', 'created_at' => now(), 'updated_at' => now()]);
        };
        foreach ([['language-twins-v1', 'checks', 'no fancy-mlm-js candidate is installed'], ['kit-v1', 'checks', 'runs only its zero-paid scripted drivers'],
            ['language-twins-v1', 'model', '--review-policy=checks']] as [$reference, $policy, $why]) {
            $report = (new TwinRunner)->run($lane($reference, $policy), $spec);
            self::assertFalse($report->isClean());
            self::assertStringContainsString($why, $report->toArray()['verdict']['reasoning'] ?? json_encode($report->toArray()));
        }
    }

    // ---------------------------------------------------------- the git workspace

    public function test_the_git_workspace_is_the_one_the_fixture_was_worked_out_for(): void
    {
        $workspace = new TwinGitWorkspace(['php', 'node']);
        try {
            $paths = $workspace->paths('php');
            $git = static function (string $dir, string ...$args): string {
                return trim((new ChildProcess(['git', ...$args], $dir))->mustRun()->getOutput());
            };
            $expected = (string) file_get_contents(TwinCases::dir('git').'/expected.json');
            foreach (explode("\n", $git($paths['repo'], 'log', '--format=%H', 'main')) as $id) {
                self::assertStringContainsString($id, $expected, 'a commit id nobody worked out');
            }
            self::assertSame($git($paths['repo'], 'rev-parse', 'main'), $git($workspace->paths('node')['repo'], 'rev-parse', 'main'));

            // The control for "no hook runs": plain git does run this one.
            $git($paths['repo'], 'push', '--quiet', 'origin', 'main:hook-control');
            self::assertFileExists($paths['repo'].'/hook-ran.txt');
            self::assertFileDoesNotExist($workspace->paths('node')['repo'].'/hook-ran.txt');
        } finally {
            $workspace->remove();
        }
        self::assertSame([], glob($this->root.'/twins/workspace/*'));
    }

    // ------------------------------------------------------------------- helpers

    private function refuses(string $why, callable $do): void
    {
        try {
            $do();
        } catch (RuntimeException $e) {
            self::assertStringContainsString($why, $e->getMessage());

            return;
        }
        self::fail("nothing refused: {$why}");
    }

    /** @param array<string,string> $files */
    private function pack(string $name, array $files, string $version, string $dir, string $as = 'packed.tgz'): string
    {
        File::ensureDirectoryExists($dir);
        $tar = $dir.'/pack-'.bin2hex(random_bytes(4)).'.tar';
        $archive = new \PharData($tar);
        foreach ($files + ['package.json' => json_encode(['name' => $name, 'version' => $version])] as $path => $text) {
            $archive->addFromString('package/'.$path, $text);
        }
        unset($archive);
        File::put($dir.'/'.$as, gzencode((string) file_get_contents($tar)));
        File::delete($tar);

        return $dir.'/'.$as;
    }

    /** @param (callable(string):void)|null $onCheckout */
    private function fakeInstall(string $repo, string $commit, ?callable $onCheckout = null): void
    {
        $package = TwinPackages::find($repo);
        File::ensureDirectoryExists($this->root.'/shared-venv/Lib/site-packages');
        Process::fake(function (PendingProcess $process) use ($package, $commit, $onCheckout) {
            $command = (array) $process->command;
            if (($proof = PythonSourceFixture::response($process)) !== null) {
                return $proof;
            }
            if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
                return $metadata;
            }
            $does = static fn (string $word): bool => in_array($word, $command, true);
            if ($does('--version')) {
                return Process::result("11.19.1\n");
            }
            if ($does('fetch')) {
                File::ensureDirectoryExists($process->path.'/.git');
                File::put($process->path.'/composer.json', json_encode(['name' => $package['name']]));
                File::put($process->path.'/CHANGELOG.md', "## [0.2.0]\n");
            }
            if ($does('checkout') && $onCheckout !== null) {
                $onCheckout((string) $process->path);
            }
            if ($does('pack')) {
                $dir = $command[array_search('--pack-destination', $command, true) + 1];
                $name = $package['companion_npm'] ?? $package['name'];
                $tarball = $this->pack($name, ['index.js' => $commit], '0.2.0', $dir);

                return Process::result(json_encode([['name' => $name, 'filename' => 'packed.tgz', 'version' => '0.2.0',
                    'integrity' => 'sha512-'.base64_encode(hash_file('sha512', $tarball, true))]]));
            }
            if ($does('venv')) {
                File::ensureDirectoryExists(end($command).'/Lib/site-packages');
            }
            if ($does('-B') && $does('-c')) {
                return Process::result(json_encode(['commit' => $commit, 'version' => '0.1.0']));
            }

            return Process::result($does('rev-parse') ? $commit : '');
        });
    }
}
