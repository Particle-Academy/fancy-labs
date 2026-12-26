<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\PythonCandidate;
use App\Lab\Cowork\CoworkBriefs;
use App\Lab\Cowork\CoworkFixture;
use App\Lab\Cowork\CoworkPackages;
use App\Lab\Cowork\CoworkRunner;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\TestLanes;
use App\Lab\Passkeys\PasskeysBriefs;
use App\Lab\Passkeys\PasskeysChecks;
use App\Lab\Passkeys\PasskeysFixture;
use App\Lab\Passkeys\PasskeysPackages;
use App\Lab\Passkeys\PasskeysRunner;
use App\Lab\Sidecar\SidecarCandidates;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\Support\PythonBehaviourFixture;
use Tests\TestCase;

/**
 * cowork-python-v1 and passkeys-python-v1: the `cowork` and `passkeys` benchmarks'
 * scenarios and checks with the Python packages as the server. Two new tests beside
 * the existing ones, each waiting for its own approval.
 */
final class PythonHostLanesTest extends TestCase
{
    use RefreshDatabase;

    private const COMMIT = 'abcdefabcdefabcdefabcdefabcdefabcdefabcd';

    // --------------------------------------------------------------- the tests

    public function test_both_tests_wait_for_their_own_approval_and_the_existing_ones_are_untouched(): void
    {
        $tests = new LabTests;
        foreach ([['cowork-python-v1', 'cowork', CoworkRunner::REFERENCE, CoworkBriefs::find('cowork-python-v1')],
            ['passkeys-python-v1', 'passkeys', PasskeysRunner::REFERENCE, PasskeysBriefs::find('passkeys-python-v1')]] as [$slug, $kind, $reference, $brief]) {
            $test = $tests->findBySlug($slug);
            $this->assertNotNull($test);
            $this->assertSame([TestSpec::LAB_SITES, $kind, 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
            $this->assertNotSame('builtin', $test['author'], 'a builtin is seeded approved; this is not');
            $this->assertSame([$brief['structural'], 'python'], [$test['structural'], $brief['backend']]);
            $lanes = (new TestLanes)->forTest($test['id']);
            $this->assertSame([['php', 'reference', null, $reference]], array_map(static fn (array $l): array => [$l['runtime'], $l['builder'], $l['model'], $l['reference']], $lanes));
        }

        $before = DB::table('lab_tests')->orderBy('id')->get()->toJson();
        (require database_path('migrations/2026_12_23_000400_add_python_cowork_and_passkeys_tests.php'))->up();
        $this->assertSame($before, DB::table('lab_tests')->orderBy('id')->get()->toJson(), 'running it again changes nothing');

        // Older migrations approve everything in these two lists.
        $this->assertSame(['cowork-laravel-v1', 'cowork-laravel-v2'], array_column(CoworkBriefs::all(), 'slug'));
        $this->assertSame(['passkeys-laravel-v1', 'passkeys-node-v1'], array_column(PasskeysBriefs::all(), 'slug'));
    }

    public function test_the_python_briefs_leave_out_no_check_the_other_legs_have(): void
    {
        $bullets = static function (string $words): array {
            preg_match_all('/^- ([^:,(]+)/m', $words, $m);

            return array_map(static fn (string $b): string => rtrim($b, ' .'), $m[1]);
        };
        $this->assertSame([], array_diff($bullets(CoworkBriefs::find('cowork-node-v1')['structural']), $bullets(CoworkBriefs::find('cowork-python-v1')['structural'])));
        $this->assertSame([], array_diff($bullets(PasskeysBriefs::find('passkeys-node-v1')['structural']), $bullets(PasskeysBriefs::find('passkeys-python-v1')['structural'])));
    }

    // ----------------------------------------------------------- the candidates

    public function test_each_package_installs_into_an_environment_of_its_own(): void
    {
        $this->assertSame(['ecosystem' => 'pypi', 'name' => 'fancy-cowork', 'target' => 'venv'], CoworkPackages::find(CoworkRunner::PYTHON));
        $this->assertSame(['ecosystem' => 'pypi', 'name' => 'fancy-passkeys', 'target' => 'venv'], PasskeysPackages::find(PasskeysRunner::PYTHON));
        $installer = new CandidateInstaller;
        foreach (['fancy-cowork-py' => 'fancy-cowork', 'fancy-passkeys-py' => 'fancy-passkeys'] as $repo => $name) {
            $this->assertSame(['ecosystem' => 'pypi', 'name' => $name, 'repo' => $repo], $installer->resolve($repo));
        }
    }

    public function test_a_lane_without_its_candidate_is_refused_before_anything_is_prepared(): void
    {
        config(['lab.certify.candidates' => $this->tempDir().'/lab-candidates.json']);

        [$laneId, $test] = $this->lane('cowork-python-v1', CoworkRunner::REFERENCE);
        $fixture = new class extends CoworkFixture
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The fixture must not be prepared for a refused lane.');
            }
        };
        $this->assertRefused((new CoworkRunner(null, $fixture))->run($laneId, $test), 'lab:install-candidate fancy-cowork-py');

        [$laneId, $test] = $this->lane('passkeys-python-v1', PasskeysRunner::REFERENCE);
        $fixture = new class extends PasskeysFixture
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The fixture must not be prepared for a refused lane.');
            }
        };
        $this->assertRefused((new PasskeysRunner(null, $fixture))->run($laneId, $test), 'lab:install-candidate fancy-passkeys-py');
    }

    public function test_only_a_candidate_in_its_own_environment_is_selected(): void
    {
        $entry = $this->candidate();
        $this->assertNotNull(PythonCandidate::selected('fancy-cowork-py', 'fancy-cowork'));
        foreach ([['kind' => 'git'], ['ecosystem' => 'npm'], ['name' => 'fancy-passkeys'], ['commit' => 'main']] as $wrong) {
            $this->record($wrong + $entry);
            $this->assertNull(PythonCandidate::selected('fancy-cowork-py', 'fancy-cowork'), json_encode($wrong));
        }
    }

    // --------------------------------------------------------------- the credit

    public function test_code_that_ran_is_credited_at_the_candidates_commit(): void
    {
        $entry = $this->candidate();
        [$credit, $report] = $this->prove($entry, [$this->measured($entry), $this->measured($entry)]);
        $this->assertSame(['fancy-cowork-py', 'fancy-cowork', 'pypi', '1.2.3', self::COMMIT],
            [$credit['repo'], $credit['name'], $credit['ecosystem'], $credit['version'], $credit['reference']]);
        $this->assertSame('flabs.python-behaviour.v1', $report['schema']);
    }

    #[DataProvider('unproven')]
    public function test_a_run_that_cannot_prove_which_code_ran_is_credited_nothing(callable $spoil, string $why): void
    {
        $entry = $this->candidate();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches($why);
        // The first process is good, so one bad one is enough.
        $this->prove($entry, [$this->measured($entry), $spoil($this->measured($entry), $entry)]);
    }

    /** @return array<string, array{callable, string}> */
    public static function unproven(): array
    {
        return [
            'the host was killed and wrote nothing' => [static fn (): ?array => null, '/missing or unreadable/'],
            'the package was installed but none of it ran' => [static function (array $r): array {
                $r['behaviour']['distributions'] = [];

                return $r;
            }, '/No request ran any fancy-cowork-py code/'],
            'no request was measured' => [static function (array $r): array {
                $r['measurement']['requests'] = 0;

                return $r;
            }, '/missing or incomplete/'],
            'another environment' => [static fn (array $r): array => ['environment' => sys_get_temp_dir()] + $r, '/did not run in the installed/'],
            'another commit' => [static function (array $r): array {
                foreach (['distributions', 'installed'] as $key) {
                    $r[$key][0]['commit'] = str_repeat('1', 40);
                }
                $r['behaviour']['distributions'][0]['commit'] = str_repeat('1', 40);

                return $r;
            }, '/did not report the selected candidate/'],
            'a file changed after the install' => [static function (array $r): array {
                File::append($r['distributions'][0]['files'][0], "# changed\n");

                return $r;
            }, '/no longer matches its recorded bytes/'],
        ];
    }

    // ---------------------------------------------------------------- the hosts

    public function test_the_hosts_run_on_the_candidates_interpreter_and_stop_cleanly(): void
    {
        $runner = new CoworkRunner;
        $job = (new ReflectionMethod($runner, 'job'))->invoke($runner, '/run', '/fixture', '/run', ['CW_SCENARIO' => '/run/scenario.json'], 'server', 'python', '/venv/python');
        $this->assertSame(['kind' => 'python', 'command' => ['/venv/python', '-I', '-B', base_path('lanes/cowork/python-host.py'), '--port', '{port}'], 'graceful' => true], $job['backend']);
        $this->assertSame('/run', $job['env']['CW_PYTHON_REPORT_DIR']);
        $this->assertSame(CoworkRunner::SOCKET_ENV, $job['pass_env']);

        $runner = new PasskeysRunner;
        $job = (new ReflectionMethod($runner, 'job'))->invoke($runner, 'python', '/run', '/fixture', null, 'spki', '/venv/python');
        $this->assertSame(['/venv/python', '-I', '-B', base_path('lanes/passkeys/python-host.py')], $job['start']['command']);
        $this->assertSame(['https', 'localhost', 'ip-literal-config'], array_keys($job['phase_env']));
        $this->assertCount(3, array_unique(array_column($job['phase_env'], 'PK_DB')), 'each phase has its own database');
        $this->assertStringContainsString("sleep(job.backend === 'laravel' ? 1_000 : 15_000)", (string) file_get_contents(base_path('lanes/passkeys/driver.mjs')));
    }

    public function test_the_hosts_import_only_the_standard_library_and_the_package(): void
    {
        foreach (['lanes/cowork/python-host.py' => 'fancy_cowork', 'lanes/passkeys/python-host.py' => 'fancy_passkeys', 'lanes/python/json_host.py' => null] as $file => $package) {
            $listed = Process::run([(string) config('lab.lanes.python'), '-I', '-B', '-c',
                'import ast,json,sys; t=ast.parse(open(sys.argv[1],encoding="utf-8").read()); n={(a.name if isinstance(x,ast.Import) else x.module).split(".")[0] for x in ast.walk(t) if isinstance(x,(ast.Import,ast.ImportFrom)) for a in x.names}; print(json.dumps(sorted(n-set(sys.stdlib_module_names))))',
                base_path($file)]);
            $this->assertSame(0, $listed->exitCode(), $listed->errorOutput());
            $this->assertSame($package === null ? [] : [$package], json_decode($listed->output(), true), $file);
        }
        $cowork = (string) file_get_contents(base_path('lanes/cowork/python-host.py'));
        $this->assertSame(1, substr_count($cowork, 'REVERB_APP_SECRET'), 'the secret is read once');
        $this->assertStringNotContainsString('CERT_NONE', $cowork);
        $this->assertStringNotContainsString('check_hostname', $cowork);
    }

    public function test_the_shared_http_host_serves_measures_and_stops(): void
    {
        $result = Process::path(base_path())->timeout(60)->run([(string) config('lab.lanes.python'), '-I', '-B', base_path('tests/python/test_json_host.py')]);
        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
    }

    public function test_a_backend_that_crashed_did_not_refuse_its_configuration(): void
    {
        $step = static function (?int $exit): bool {
            $row = ['name' => 'ip-literal-config-refused', 'booted' => false, 'message' => 'x'] + ($exit === null ? [] : ['exit' => $exit]);
            $steps = PasskeysChecks::evaluate(['scenarios' => [$row]], [])['steps'];

            return collect($steps)->firstWhere('call', 'ip-literal-config-refused')['pass'];
        };
        $this->assertTrue($step(3));
        $this->assertFalse($step(1));
    }

    // ------------------------------------------------------------------ helpers

    private function assertRefused(KitSiteReport $report, string $command): void
    {
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString($command, $report->structural->reasoning);
        $this->assertSame('python', $report->stack['backend']);
        $this->assertArrayNotHasKey('used_packages', $report->detail);
    }

    /** Approved in this test's own database only: a run needs an approved test. @return array{0:int, 1:LabTest} */
    private function lane(string $slug, string $reference): array
    {
        Queue::fake();
        foreach (CoworkRunner::SOCKET_ENV as $name) {
            $was = getenv($name);
            putenv($name.'=placeholder');
            $this->beforeApplicationDestroyed(static fn () => putenv($was === false ? $name : $name.'='.$was));
        }
        $tests = new LabTests;
        $tests->approve((int) $tests->findBySlug($slug)['id']);
        $row = $tests->findBySlug($slug);
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => $reference]], reviewPolicy: 'checks');

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    /** An installed candidate: a real package file with its RECORD, and the snapshot the installer takes. @return array<string,mixed> */
    private function candidate(): array
    {
        $root = $this->tempDir();
        config(['lab.cowork.root' => $root, 'lab.certify.candidates' => $root.'/lab-candidates.json']);
        $candidates = (new SidecarCandidates)->root('fancy-cowork-py');
        PythonBehaviourFixture::report($candidates.'/install-one/venv', 'fancy-cowork', self::COMMIT, 'fancy-cowork-py');
        $entry = ['ecosystem' => 'pypi', 'name' => 'fancy-cowork', 'kind' => 'isolated-python', 'path' => $candidates.'/install-one', 'version' => '1.2.3', 'commit' => self::COMMIT];
        $entry['artifact'] = (new FixtureCandidateHistory($candidates))->snapshot($entry);
        $this->record($entry);

        return $entry;
    }

    /** @param array<string,mixed> $entry */
    private function record(array $entry): void
    {
        File::put((string) config('lab.certify.candidates'), json_encode(['fancy-cowork-py' => $entry], JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $entry @return array<string,mixed> */
    private function measured(array $entry): array
    {
        return PythonBehaviourFixture::report($entry['path'].'/venv', 'fancy-cowork', self::COMMIT, 'fancy-cowork-py');
    }

    /**
     * @param  array<string,mixed>  $entry
     * @param  list<array<string,mixed>|null>  $reports
     * @return array{0: array<string,mixed>, 1: array<string,mixed>}
     */
    private function prove(array $entry, array $reports): array
    {
        $files = [];
        foreach ($reports as $i => $report) {
            $files[] = $file = dirname($entry['path'], 2).'/report-'.$i.'.json';
            if ($report !== null) {
                File::put($file, json_encode($report, JSON_THROW_ON_ERROR));
            }
        }

        return PythonCandidate::selected('fancy-cowork-py', 'fancy-cowork')->proven($files);
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/python-hosts-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
