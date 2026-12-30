<?php

declare(strict_types=1);

use App\Jobs\RunLaneJob;
use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\Benchmarks;
use App\Lab\ConnectorForward\ConnectorForwardPackages;
use App\Lab\Cowork\CoworkPackages;
use App\Lab\GitAdapter\GitAdapterPackages;
use App\Lab\GitAdapter\GitAdapterRunner;
use App\Lab\Graph\GraphRunner;
use App\Lab\Hermetic;
use App\Lab\HttpGuard\HttpGuardRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\LanguageTwins\TwinPackages;
use App\Lab\LaravelHost\LaravelHostPackages;
use App\Lab\LaravelHost\LaravelHostRunner;
use App\Lab\Sidecar\SidecarBriefs;
use App\Lab\Sidecar\SidecarHost;
use App\Lab\Sidecar\SidecarRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use FancyFlow\Laravel\Models\Workflow as WorkflowModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/*
 * A benchmark's companion packages are known before it runs, so a run that
 * would be refused for lacking one is refused BEFORE any lane, fixture or host
 * exists, naming every missing repo at once. `lab:certify --plan` shows the
 * same facts per test. Certification itself is untouched.
 */

uses(TestCase::class, RefreshDatabase::class);

const PREFLIGHT_SHA = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

beforeEach(function () {
    $this->preflightDir = storage_path('framework/testing/preflight-'.bin2hex(random_bytes(5)));
    File::ensureDirectoryExists($this->preflightDir.'/kit');
    config([
        'lab.certify.candidates' => $this->preflightDir.'/candidates.json',
        'lab.kit_site.root' => $this->preflightDir.'/kit',
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->preflightDir);
});

function preflightHost(string $name): array
{
    return ['ecosystem' => 'packagist', 'kind' => 'host-path', 'name' => $name, 'commit' => PREFLIGHT_SHA, 'path' => 'C:/fixture/missing/'.$name];
}

function preflightTarball(string $name): array
{
    return ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => $name, 'commit' => PREFLIGHT_SHA,
        'tarball' => 'C:/fixture/missing/pkg.tgz', 'integrity' => 'sha512-x', 'version' => '1.0.0'];
}

function preflightState(array $state): void
{
    File::put((string) config('lab.certify.candidates'), json_encode($state));
}

function preflightSiteState(array $state): void
{
    File::put(config('lab.kit_site.root').'/candidates.json', json_encode($state));
}

/** A real test of a benchmark kind, by its seeded slug, approved so it can run. */
function preflightTest(string $slug): array
{
    $test = (new LabTests)->resolve($slug);
    expect($test)->not->toBeNull("the seeded test {$slug} exists");
    DB::table('lab_tests')->where('id', $test['id'])->update(['status' => LabTests::STATUS_APPROVED]);

    return (new LabTests)->find($test['id']);
}

/** The same test with a kind nothing declares, its digest still valid so only the kind is wrong. */
function preflightUndeclared(array $test): array
{
    DB::table('lab_tests')->where('id', $test['id'])->update(['kind' => 'a-kind-nobody-declared']);
    $changed = (new LabTests)->find($test['id']);
    DB::table('lab_tests')->where('id', $test['id'])->update(['digest' => LabTests::specOf($changed)->digest()]);

    return (new LabTests)->find($test['id']);
}

function preflightCounts(): array
{
    return ['runs' => DB::table('lab_runs')->count(), 'lanes' => DB::table('lab_lanes')->count(), 'tests' => DB::table('lab_tests')->count()];
}

// ---------------------------------------------------------------- declarations

test('every benchmark kind declares its requirements, and exactly these', function (string $kind, array $repos) {
    expect(BenchmarkCandidates::declared($kind))->toBe($repos);
})->with([
    'page' => ['page', []],
    'site' => ['site', []],
    'copilot' => ['copilot', []],
    'sidecar' => ['sidecar', ['fancy-service-token', 'fancy-service-token-js', 'fancy-service-token-py']],
    'passkeys' => ['passkeys', ['fancy-passkeys-js', 'fancy-passkeys-php', 'fancy-passkeys-py', 'fancy-passkeys-ui']],
    'cowork' => ['cowork', ['agent-integrations', 'fancy-cowork-js', 'fancy-cowork-php', 'fancy-cowork-py', 'fancy-query']],
    'agent-chat' => ['agent-chat', ['fancy-chat-js', 'fancy-chat-php', 'fancy-chat-ui']],
    'cli' => ['cli', ['fancy-ui-cli']],
    'fun-lab' => ['fun-lab', ['fancy-fun-lab-js', 'fancy-fun-lab-py', 'laravel-fun-lab']],
    'sign' => ['sign', ['fancy-sign-php', 'fancy-sign-ui', 'fine-print']],
    'template' => ['template', ['fancy-template', 'fancy-template-ui']],
    'pixel' => ['pixel', ['fancy-heuristics', 'fancy-pixel']],
    'graph' => ['graph', ['fancy-3d', 'fancy-3d-three', 'fancy-graph']],
    'map' => ['map', ['fancy-map']],
    'screens' => ['screens', ['fancy-screens']],
    'http-guard' => ['http-guard', ['fancy-http-errors', 'fancy-http-guard', 'fancy-http-guard-py']],
    'git-adapter' => ['git-adapter', ['fancy-git-bitbucket-js', 'fancy-git-bitbucket-php', 'fancy-git-github-js', 'fancy-git-github-php', 'fancy-git-gitlab-js', 'fancy-git-gitlab-php']],
    'laravel-jobs' => ['laravel-jobs', ['job-board', 'laravel-jobs']],
    'language-twins' => ['language-twins', ['fancy-formula', 'fancy-git-bitbucket-py', 'fancy-git-github-py', 'fancy-git-gitlab-py', 'fancy-git-py', 'fancy-mlm-js', 'fancy-mlm-py', 'fancy-seo-js', 'fancy-x-files-js', 'fancy-x-files-py']],
    'laravel-host' => ['laravel-host', ['fancy-audit-log', 'fancy-live', 'fancy-mlm-php', 'fancy-seo', 'fancy-x-files', 'laravel-courses', 'laravel-feature-management-system', 'teachers-aid']],
    'connector-forward' => ['connector-forward', ['fancy-connector-core']],
    'inertia-server' => ['inertia-server', ['fancy-inertia-server', 'fancy-inertia-server-js']],
    'code-editor' => ['code-editor', ['fancy-code']],
    'devtools-panel' => ['devtools-panel', ['fancy-devtools']],
    'react-native' => ['react-native', ['react-native-fancy']],
    'advisor' => ['advisor', []],
]);

test('no site kind is left without a declaration', function () {
    foreach (TestSpec::SITE_KINDS as $kind) {
        expect(BenchmarkCandidates::declared($kind))->toBeArray();
    }
});

test('an undeclared kind has no requirements to report, so it throws rather than returning none', function () {
    BenchmarkCandidates::declared('a-kind-nobody-declared');
})->throws(RuntimeException::class);

/**
 * Every run-time "candidate is installed" refusal, resolved to the repos it can
 * name. An expression this cannot resolve FAILS, so a new guard cannot slip past
 * by being written differently.
 *
 * @return list<array{file:string, line:int, kinds:list<string>, repos:list<string>}>
 */
function preflightGuards(): array
{
    $kindsByDirectory = [
        'AgentChat' => ['agent-chat'], 'Cli' => ['cli'], 'ConnectorForward' => ['connector-forward'], 'Cowork' => ['cowork'],
        'FunLab' => ['fun-lab'], 'GitAdapter' => ['git-adapter'], 'Graph' => ['graph'], 'Map' => ['map'], 'Passkeys' => ['passkeys'], 'Pixel' => ['pixel'],
        'Sign' => ['sign'], 'Template' => ['template'], 'Screens' => ['screens'], 'LanguageTwins' => ['language-twins'],
    ];
    $guards = [];

    foreach (File::allFiles(app_path('Lab')) as $file) {
        $lines = preg_split('/\R/', (string) file_get_contents($file->getPathname()));
        foreach ($lines as $index => $line) {
            // Any code line, however it is phrased around the message: only comments are skipped.
            if (preg_match('/^\s*(\*|\/\*|\/\/)/', $line) === 1
                || preg_match('/\bno\b.*candidate is (installed|in the kit site project)/i', $line) !== 1) {
                continue;
            }
            $directory = basename(dirname($file->getPathname()));
            $where = $directory.'/'.$file->getFilename().':'.($index + 1);

            if ($file->getFilename() === 'SidecarHost.php') {
                // Shared by five benchmarks; each factory names its own repo.
                foreach ([
                    'sidecar' => [(new SidecarHost)->repo()],
                    'passkeys' => [SidecarHost::forPasskeys()->repo()],
                    'cowork' => [SidecarHost::forCowork()->repo()],
                    'http-guard' => [SidecarHost::forHttpGuard()->repo()],
                    'laravel-jobs' => [SidecarHost::forLaravelJobs()->repo()],
                    'laravel-host' => array_map(static fn (string $r): string => SidecarHost::forLaravelHost($r)->repo(), array_keys(LaravelHostPackages::all())),
                ] as $kind => $repos) {
                    $guards[] = ['file' => $where, 'line' => $index + 1, 'kinds' => [$kind], 'repos' => $repos];
                }

                continue;
            }

            $kinds = $kindsByDirectory[$directory] ?? throw new RuntimeException("{$where}: a candidate guard in a directory no benchmark is mapped to.");
            $guards[] = ['file' => $where, 'line' => $index + 1, 'kinds' => $kinds, 'repos' => preflightGuardRepos($file->getPathname(), $lines, $index, $where)];
        }
    }

    return $guards;
}

/** @param list<string> $lines */
function preflightGuardRepos(string $path, array $lines, int $index, string $where): array
{
    $line = $lines[$index];
    $source = (string) file_get_contents($path);
    preg_match('/namespace ([^;]+);/', $source, $ns);
    preg_match('/(?:final )?class (\w+)/', $source, $cl);
    $class = $ns[1].'\\'.$cl[1];

    if (str_starts_with($class, 'App\\Lab\\LanguageTwins\\')) {
        // Every guard there names a target of the family it is given.
        return array_keys(TwinPackages::all());
    }
    if (preg_match('/\bno ([a-z][a-z0-9-]+) candidate is/i', $line, $m) === 1) {
        return [$m[1]];
    }
    if (str_contains($line, "'.self::REPO.'")) {
        return [constant($class.'::REPO')];
    }
    if (str_contains($line, '{$adapter}')) {
        $target = str_contains($lines[$index - 2].$lines[$index - 1], "'host'") ? 'host' : 'fixture';

        return array_map(static fn (string $p): string => GitAdapterPackages::adapter($p, $target), GitAdapterPackages::PROVIDERS);
    }
    if (str_contains($line, 'implode(\' or \', $missing)')) {
        return array_keys(CoworkPackages::SITE_PROJECT);
    }
    if (str_contains($line, '{$repo}')) {
        for ($i = $index; $i >= max(0, $index - 6); $i--) {
            if (preg_match('/foreach \((.+) as \$repo\)/', $lines[$i], $loop) !== 1) {
                continue;
            }
            if (preg_match('/^\[(self::\w+(?:, self::\w+)*)\]$/', $loop[1], $list) === 1) {
                return array_map(static fn (string $c): string => constant($class.'::'.substr(trim($c), 6)), explode(',', $list[1]));
            }
            if (preg_match('/^(\w+)::(\w+)\(\)$/', $loop[1], $call) === 1) {
                return ($ns[1].'\\'.$call[1])::{$call[2]}();
            }
        }
    }

    throw new RuntimeException("{$where}: cannot resolve which repo this candidate guard names: ".trim($line));
}

test('the guard scan finds the known guards, so an empty scan cannot pass', function () {
    $guards = preflightGuards();
    $named = array_merge(...array_column($guards, 'repos'));

    expect(count($guards))->toBeGreaterThanOrEqual(20)
        ->and($named)->toContain('fancy-chat-js', 'fancy-chat-php', 'fancy-chat-ui', 'fancy-fun-lab-py', 'fancy-cowork-js', 'agent-integrations', 'fancy-connector-core', 'fancy-git-gitlab-php');
});

test('every run-time candidate check names only repos its benchmark declares', function () {
    $omitted = [];
    foreach (preflightGuards() as $guard) {
        $declared = array_merge(...array_map(BenchmarkCandidates::declared(...), $guard['kinds']));
        foreach (array_diff($guard['repos'], $declared) as $repo) {
            $omitted[] = "{$guard['file']} checks {$repo}, which ".implode('/', $guard['kinds']).' does not declare';
        }
    }

    expect($omitted)->toBe([]);
});

/**
 * Every run-time "the run did not load X, so it measured nothing" coverage
 * check, resolved to the repos it can name. This is the second refusal a run
 * has: it does not say "no candidate is installed", it fails the run after the
 * fact, so the guard scan above never saw it (http-guard's Python and npm legs,
 * run 1307). An expression this cannot resolve FAILS.
 *
 * @return list<array{file:string, kinds:list<string>, repos:list<string>}>
 */
function preflightMustLoads(): array
{
    $kindsByDirectory = [
        'AgentChat' => ['agent-chat'], 'ConnectorForward' => ['connector-forward'], 'Cowork' => ['cowork'], 'FunLab' => ['fun-lab'],
        'GitAdapter' => ['git-adapter'], 'Graph' => ['graph'], 'HttpGuard' => ['http-guard'], 'LaravelHost' => ['laravel-host'], 'LaravelJobs' => ['laravel-jobs'],
        'Passkeys' => ['passkeys'], 'Pixel' => ['pixel'], 'Sidecar' => ['sidecar'], 'Sign' => ['sign'], 'Template' => ['template'],
    ];
    $checks = [];

    foreach (File::allFiles(app_path('Lab')) as $file) {
        $lines = preg_split('/\R/', (string) file_get_contents($file->getPathname()));
        foreach ($lines as $index => $line) {
            if (preg_match('/^\s*(\*|\/\*|\/\/)/', $line) === 1 || preg_match('/did not load .*measured nothing/', $line) !== 1) {
                continue;
            }
            $directory = basename(dirname($file->getPathname()));
            $where = $directory.'/'.$file->getFilename().':'.($index + 1);
            $kinds = $kindsByDirectory[$directory] ?? throw new RuntimeException("{$where}: a must-load check in a directory no benchmark is mapped to.");
            $checks[] = ['file' => $where, 'kinds' => $kinds, 'repos' => preflightMustLoadRepos($file->getPathname(), $lines, $index, $where)];
        }
    }

    return $checks;
}

/** @param list<string> $lines */
function preflightMustLoadRepos(string $path, array $lines, int $index, string $where): array
{
    $source = (string) file_get_contents($path);
    preg_match('/namespace ([^;]+);/', $source, $ns);
    preg_match('/^(?:final |abstract |readonly )*class (\w+)/m', $source, $cl);
    $class = $ns[1].'\\'.$cl[1];
    $flatten = static function (mixed $value) use (&$flatten): array {
        return is_array($value) ? array_merge([], ...array_map($flatten, array_values($value))) : [$value];
    };
    // A must-load entry is a repo, or ecosystem:name for a benchmark that names packages.
    $repoOf = static function (string $entry) use ($where): string {
        if (! str_contains($entry, ':')) {
            return $entry;
        }
        [$ecosystem, $name] = explode(':', $entry, 2);
        $repo = match ([$ecosystem, $name]) {
            ['npm', ConnectorForwardPackages::NPM_NAME], ['packagist', ConnectorForwardPackages::COMPOSER_NAME] => ConnectorForwardPackages::REPO,
            default => null,
        };

        return $repo ?? throw new RuntimeException("{$where}: cannot resolve the must-load package {$entry} to a repo.");
    };

    for ($i = $index; $i >= max(0, $index - 8); $i--) {
        if (preg_match('/foreach \((.+) as \$\w+\)/', $lines[$i], $loop) === 1) {
            $expression = trim($loop[1]);
            if (preg_match('/^self::MUST_LOAD\b/', $expression) === 1) {
                // Private on some runners, so read it the way PHP does rather than through visibility.
                return array_values(array_unique(array_map($repoOf, $flatten((new ReflectionClassConstant($class, 'MUST_LOAD'))->getValue()))));
            }
            if ($class === GraphRunner::class && preg_match('/^self::mustLoad\(\$\w+, \$\w+\)$/', $expression) === 1) {
                // Graph has two independently selected peers. Resolve its exact
                // boolean domain; unknown signatures still refuse below.
                $domain = [[false, false], [false, true], [true, false], [true, true]];

                return array_values(array_unique(array_merge(...array_map(static fn (array $arguments): array => $class::mustLoad(...$arguments), $domain))));
            }
            if (preg_match('/^self::mustLoad\(\$\w+\)$/', $expression) === 1) {
                $domain = match ($class) {
                    GitAdapterRunner::class => GitAdapterPackages::PROVIDERS,
                    SidecarRunner::class => array_values(array_unique(array_column(SidecarBriefs::all(), 'sidecar'))),
                    GraphRunner::class => [false, true],
                    default => throw new RuntimeException("{$where}: no domain is known for {$class}::mustLoad()."),
                };

                return array_values(array_unique(array_merge(...array_map(static fn (string|bool $d): array => $class::mustLoad($d), $domain))));
            }

            throw new RuntimeException("{$where}: cannot resolve which repos this must-load loop names: {$expression}");
        }
        if (preg_match('/in_array\(\$repo, array_column\(\$used/', $lines[$i]) === 1 && $class === LaravelHostRunner::class) {
            // One lane per package under test: the repo is the lane's own.
            return array_keys(LaravelHostPackages::all());
        }
    }

    throw new RuntimeException("{$where}: cannot resolve which repos this must-load check names: ".trim($lines[$index]));
}

test('the must-load scan finds the known checks, so an empty scan cannot pass', function () {
    $checks = preflightMustLoads();
    $named = array_merge(...array_column($checks, 'repos'));

    expect(count($checks))->toBeGreaterThanOrEqual(14)
        ->and(array_unique(array_merge(...array_column($checks, 'kinds'))))->toContain('http-guard', 'sidecar', 'laravel-jobs', 'laravel-host', 'connector-forward')
        ->and($named)->toContain('fancy-http-guard', 'fancy-http-guard-py', 'fancy-http-errors', 'fancy-service-token-py', 'fancy-service-token-js', 'job-board', 'fancy-connector-core', 'fancy-graph', 'fancy-3d-three', 'fancy-3d');
});

test('every repo a run must load is a repo its benchmark declares', function () {
    $omitted = [];
    foreach (preflightMustLoads() as $check) {
        $declared = array_merge(...array_map(BenchmarkCandidates::declared(...), $check['kinds']));
        foreach (array_diff($check['repos'], $declared) as $repo) {
            $omitted[] = "{$check['file']} must load {$repo}, which ".implode('/', $check['kinds']).' does not declare';
        }
    }

    expect($omitted)->toBe([]);
});

test('http-guard requires exactly what its runner must load', function () {
    expect(BenchmarkCandidates::declared('http-guard'))->toEqualCanonicalizing(HttpGuardRunner::MUST_LOAD)
        ->and(array_column((new BenchmarkCandidates)->assess(preflightTest('http-guard-envelope-v1'))['required'], 'repo'))
        ->toBe(['fancy-http-errors', 'fancy-http-guard', 'fancy-http-guard-py']);
});

test('a sidecar test requires the host package and its own language leg', function () {
    $candidates = new BenchmarkCandidates;
    $repos = static fn (array $assessment): array => array_column($assessment['required'], 'repo');

    expect($repos($candidates->assess(preflightTest('sidecar-auth-python-v1'))))->toBe(['fancy-service-token', 'fancy-service-token-py'])
        ->and($repos($candidates->assess(preflightTest('sidecar-auth-node-v1'))))->toBe(['fancy-service-token', 'fancy-service-token-js']);
});

// ------------------------------------------------------------------ assessment

test('requirements follow the brief and the lane, not just the kind', function () {
    $candidates = new BenchmarkCandidates;
    $repos = static fn (array $assessment): array => array_column($assessment['required'], 'repo');

    expect($repos($candidates->assess(preflightTest('passkeys-laravel-v1'))))->toBe(['fancy-passkeys-php', 'fancy-passkeys-ui'])
        ->and($repos($candidates->assess(preflightTest('passkeys-node-v1'))))->toBe(['fancy-passkeys-js', 'fancy-passkeys-ui'])
        ->and($repos($candidates->assess(preflightTest('passkeys-python-v1'))))->toBe(['fancy-passkeys-py', 'fancy-passkeys-ui'])
        ->and($repos($candidates->assess(preflightTest('cowork-laravel-v1'))))->toBe(['agent-integrations', 'fancy-cowork-php', 'fancy-query'])
        ->and($repos($candidates->assess(preflightTest('cowork-node-v1'))))->toBe(['agent-integrations', 'fancy-cowork-js', 'fancy-query'])
        ->and($repos($candidates->assess(preflightTest('cowork-python-v1'))))->toBe(['agent-integrations', 'fancy-cowork-py', 'fancy-query'])
        ->and($repos($candidates->assess(preflightTest('git-adapter-gitlab-v1'))))->toBe(['fancy-git-gitlab-js', 'fancy-git-gitlab-php'])
        ->and($repos($candidates->assess(preflightTest('fancy-seo-host-v1'))))->toBe(['fancy-seo'])
        ->and($repos($candidates->assess(preflightTest('template-quote-v1'), [['builder' => 'reference', 'reference' => 'template-v1']])))->toBe(['fancy-template'])
        ->and($repos($candidates->assess(preflightTest('template-quote-v1'), [['builder' => 'reference', 'reference' => 'template-builder-v1']])))->toBe(['fancy-template', 'fancy-template-ui']);
});

test('a candidate of the wrong shape does not count as installed, as it does not at run time', function () {
    preflightState(['fancy-chat-js' => preflightHost('@particle-academy/fancy-chat-js')]);

    $js = collect((new BenchmarkCandidates)->assess(preflightTest('agent-chat-laravel-v1'))['required'])->firstWhere('repo', 'fancy-chat-js');

    expect($js['installed'])->toBeFalse();
});

test('job-board is required with or without a react-fancy peer, as the run must load it, and a conflict fails closed', function () {
    $test = preflightTest('laravel-jobs-host-v1');

    // drive.mjs imports job-board from its retained runtime, or the lab's
    // node_modules without one, which does not hold it: either way the run must load it.
    $assessment = (new BenchmarkCandidates)->assess($test);
    expect(array_column($assessment['required'], 'repo'))->toBe(['job-board', 'laravel-jobs'])
        ->and($assessment['missing'])->toContain('job-board');

    // The shared record with no site-project selection is what selected() refuses.
    preflightState(['react-fancy' => preflightTarball('@particle-academy/react-fancy')]);
    $assessment = (new BenchmarkCandidates)->assess($test);

    expect($assessment['determined'])->toBeFalse()
        ->and($assessment['problem'])->toContain('react-fancy');
});

// ------------------------------------------------------------------- lab:run

test('lab:run refuses before anything exists, naming every missing repo with its command', function () {
    Queue::fake();
    preflightTest('agent-chat-laravel-v1');
    preflightState(['fancy-chat-ui' => preflightTarball('@particle-academy/fancy-chat-ui')]);
    $before = preflightCounts();

    $exit = Artisan::call('lab:run', ['tests' => ['agent-chat-laravel-v1'], '--review-policy' => 'checks', '--no-learnings' => true]);
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain('php artisan lab:install-candidate fancy-chat-js <sha>')
        ->and($output)->toContain('php artisan lab:install-candidate fancy-chat-php <sha>')
        ->and($output)->not->toContain('lab:install-candidate fancy-chat-ui')
        ->and(preflightCounts())->toBe($before);
    Queue::assertNothingPushed();
});

test('lab:run refuses before the hermetic setup writes anything or the tools resolve', function () {
    Queue::fake();
    preflightTest('agent-chat-laravel-v1');
    $subflow = Hermetic::SUBFLOW_NAME;
    WorkflowModel::query()->where('name', $subflow)->delete();

    Artisan::call('lab:run', ['tests' => ['agent-chat-laravel-v1'], '--review-policy' => 'checks', '--no-learnings' => true]);

    expect(WorkflowModel::query()->where('name', $subflow)->count())->toBe(0)
        ->and(Artisan::output())->not->toContain('tools:');
});

test('a test that is not approved keeps its own refusal rather than a candidate list', function () {
    Queue::fake();
    $test = (new LabTests)->resolve('agent-chat-laravel-v1');
    expect($test['status'])->not->toBe(LabTests::STATUS_APPROVED);
    $before = preflightCounts();

    $exit = Artisan::call('lab:run', ['tests' => ['agent-chat-laravel-v1'], '--review-policy' => 'checks', '--no-learnings' => true]);
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain('only an approved test can run')
        ->and($output)->not->toContain('lab:install-candidate')
        ->and(preflightCounts())->toBe($before);
});

test('lab:run names every missing repo across every requested test at once', function () {
    Queue::fake();
    preflightTest('agent-chat-laravel-v1');
    preflightTest('cowork-laravel-v1');
    $before = preflightCounts();

    $exit = Artisan::call('lab:run', ['tests' => ['agent-chat-laravel-v1', 'cowork-laravel-v1'], '--review-policy' => 'checks', '--no-learnings' => true]);
    $output = Artisan::output();

    expect($exit)->toBe(1);
    foreach (['fancy-chat-js', 'fancy-chat-php', 'fancy-chat-ui', 'fancy-cowork-php'] as $repo) {
        expect($output)->toContain("php artisan lab:install-candidate {$repo} <sha>");
    }
    expect($output)->toContain('php artisan lab:install-candidate agent-integrations <sha> --into=site-project')
        ->and($output)->toContain('php artisan lab:install-candidate fancy-query <sha> --into=site-project')
        ->and(preflightCounts())->toBe($before);
    Queue::assertNothingPushed();
});

test('lab:run starts the run when every required candidate is installed', function () {
    Queue::fake();
    preflightTest('agent-chat-laravel-v1');
    preflightState([
        'fancy-chat-php' => preflightHost('particle-academy/fancy-chat-php'),
        'fancy-chat-js' => preflightTarball('@particle-academy/fancy-chat-js'),
        'fancy-chat-ui' => preflightTarball('@particle-academy/fancy-chat-ui'),
    ]);
    $before = DB::table('lab_runs')->count();
    $subflow = Hermetic::SUBFLOW_NAME;
    WorkflowModel::query()->where('name', $subflow)->delete();

    Artisan::call('lab:run', ['tests' => ['agent-chat-laravel-v1'], '--review-policy' => 'checks', '--no-learnings' => true]);

    // The positive control for the refusal tests: this path DOES run the setup.
    expect(DB::table('lab_runs')->count())->toBe($before + 1)
        ->and(WorkflowModel::query()->where('name', $subflow)->count())->toBe(1);
    Queue::assertPushed(RunLaneJob::class);
});

test('lab:run judges the lanes it was ASKED for, so --lane decides a lane-dependent requirement', function () {
    Queue::fake();
    preflightTest('template-quote-v1');
    preflightState(['fancy-template' => preflightHost('particle-academy/fancy-template')]);
    $before = preflightCounts();

    $exit = Artisan::call('lab:run', ['tests' => ['template-quote-v1'], '--lane' => ['php:reference:template-builder-v1'], '--review-policy' => 'checks', '--no-learnings' => true]);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('php artisan lab:install-candidate fancy-template-ui <sha>')
        ->and(preflightCounts())->toBe($before);
});

test('lab:run fails closed on a benchmark whose requirements cannot be determined', function () {
    Queue::fake();
    $test = preflightUndeclared(preflightTest('agent-chat-laravel-v1'));
    $before = preflightCounts();

    $exit = Artisan::call('lab:run', ['tests' => [$test['key']], '--review-policy' => 'checks', '--no-learnings' => true]);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('cannot be determined')
        ->and(preflightCounts())->toBe($before);
    Queue::assertNothingPushed();
});

test('lab:run fails closed when the candidate state cannot be read', function () {
    Queue::fake();
    preflightTest('agent-chat-laravel-v1');
    File::put((string) config('lab.certify.candidates'), '{not json');
    $before = preflightCounts();

    $exit = Artisan::call('lab:run', ['tests' => ['agent-chat-laravel-v1'], '--review-policy' => 'checks', '--no-learnings' => true]);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('cannot be determined')
        ->and(preflightCounts())->toBe($before);
    Queue::assertNothingPushed();
});

// ------------------------------------------------------------- lab:certify --plan

/** One benchmark over one test, so the plan for fancy-chat-ui is exactly that test. */
function preflightPlanFixture(): array
{
    $test = preflightTest('agent-chat-laravel-v1');
    (new Benchmarks)->save('agent-chat', 'Agent chat', [$test['id']], ['fancy-chat-ui']);

    return $test;
}

test('the plan JSON shows each required candidate per test, and that a run would be refused', function () {
    $test = preflightPlanFixture();
    preflightState(['fancy-chat-ui' => preflightTarball('@particle-academy/fancy-chat-ui')]);

    $exit = Artisan::call('lab:certify', ['package' => 'fancy-chat-ui', 'version' => '0.4.1', 'commit' => PREFLIGHT_SHA, '--plan' => true, '--json' => true]);
    $plan = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $row = collect($plan['requirements'])->firstWhere('test', $test['key']);
    $candidates = collect($row['candidates']['required'])->keyBy('repo');

    expect($exit)->toBe(1)
        ->and($plan['satisfied'])->toBeFalse()
        ->and($row['candidates']['determined'])->toBeTrue()
        ->and($candidates['fancy-chat-ui']['installed'])->toBeTrue()
        ->and($candidates['fancy-chat-js']['installed'])->toBeFalse()
        ->and($candidates['fancy-chat-php']['installed'])->toBeFalse()
        ->and($plan['run_preflight']['ready'])->toBeFalse()
        ->and($plan['run_preflight']['missing'])->toContain('fancy-chat-js', 'fancy-chat-php')
        ->and($plan['run_preflight']['install'])->toContain('php artisan lab:install-candidate fancy-chat-js <sha>')
        ->and($plan['signed'])->toBeFalse()
        ->and($plan['published'])->toBeFalse();
});

test('the plan for fancy-http-guard lists all three repos its run must load, not just the host package', function () {
    $test = preflightTest('http-guard-envelope-v1');
    (new Benchmarks)->save('http-guard', 'HTTP guard', [$test['id']], ['fancy-http-guard']);
    preflightState(['fancy-http-guard' => preflightHost('particle-academy/fancy-http-guard')]);

    $exit = Artisan::call('lab:certify', ['package' => 'fancy-http-guard', 'version' => '0.3.0', 'commit' => PREFLIGHT_SHA, '--plan' => true, '--json' => true]);
    $plan = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $row = collect($plan['requirements'])->firstWhere('test', $test['key']);
    $candidates = collect($row['candidates']['required'])->keyBy('repo');

    expect($exit)->toBe(1)
        ->and($candidates->keys()->all())->toBe(['fancy-http-errors', 'fancy-http-guard', 'fancy-http-guard-py'])
        ->and($candidates['fancy-http-guard']['installed'])->toBeTrue()
        ->and($candidates['fancy-http-guard-py']['installed'])->toBeFalse()
        ->and($candidates['fancy-http-errors']['installed'])->toBeFalse()
        ->and($plan['run_preflight']['ready'])->toBeFalse()
        ->and($plan['run_preflight']['missing'])->toBe(['fancy-http-errors', 'fancy-http-guard-py'])
        ->and($plan['run_preflight']['install'])->toBe([
            'php artisan lab:install-candidate fancy-http-errors <sha>',
            'php artisan lab:install-candidate fancy-http-guard-py <sha>',
        ]);
});

test('a language leg counts as installed only as the retained environment the runner selects', function () {
    // A packed-only tarball is never loaded by the lab's Node runtime, so it is absent at run time too.
    preflightState([
        'fancy-http-guard' => preflightHost('particle-academy/fancy-http-guard'),
        'fancy-http-errors' => preflightTarball('@particle-academy/fancy-http-errors'),
        'fancy-http-guard-py' => ['ecosystem' => 'pypi', 'kind' => 'isolated-python', 'name' => 'fancy-http-guard', 'commit' => PREFLIGHT_SHA, 'path' => 'C:/fixture/missing/py'],
    ]);

    expect((new BenchmarkCandidates)->assess(preflightTest('http-guard-envelope-v1'))['missing'])->toBe(['fancy-http-errors']);
});

test('the plan text names each candidate and says the run would be refused', function () {
    preflightPlanFixture();
    preflightState(['fancy-chat-ui' => preflightTarball('@particle-academy/fancy-chat-ui')]);

    Artisan::call('lab:certify', ['package' => 'fancy-chat-ui', 'version' => '0.4.1', 'commit' => PREFLIGHT_SHA, '--plan' => true]);
    $output = Artisan::output();

    expect($output)->toContain('fancy-chat-ui: installed')
        ->and($output)->toContain('fancy-chat-js: MISSING')
        ->and($output)->toContain('fancy-chat-php: MISSING')
        ->and($output)->toContain('A new lab:run would be REFUSED')
        ->and($output)->toContain('php artisan lab:install-candidate fancy-chat-php <sha>');
});

test('the plan reports a ready run when every candidate is installed', function () {
    preflightPlanFixture();
    preflightState([
        'fancy-chat-php' => preflightHost('particle-academy/fancy-chat-php'),
        'fancy-chat-js' => preflightTarball('@particle-academy/fancy-chat-js'),
        'fancy-chat-ui' => preflightTarball('@particle-academy/fancy-chat-ui'),
    ]);

    Artisan::call('lab:certify', ['package' => 'fancy-chat-ui', 'version' => '0.4.1', 'commit' => PREFLIGHT_SHA, '--plan' => true, '--json' => true]);
    $plan = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($plan['run_preflight']['ready'])->toBeTrue()
        ->and($plan['run_preflight']['missing'])->toBe([])
        ->and($plan['satisfied'])->toBeFalse('installed candidates are not evidence: certification still needs the runs');
});

test('the plan is read-only', function () {
    preflightPlanFixture();
    preflightState(['fancy-chat-ui' => preflightTarball('@particle-academy/fancy-chat-ui')]);
    $file = (string) config('lab.certify.candidates');
    $bytes = (string) file_get_contents($file);
    $before = preflightCounts();
    $listing = collect(File::allFiles($this->preflightDir))->map->getPathname()->sort()->values()->all();

    Artisan::call('lab:certify', ['package' => 'fancy-chat-ui', 'version' => '0.4.1', 'commit' => PREFLIGHT_SHA, '--plan' => true]);

    expect((string) file_get_contents($file))->toBe($bytes)
        ->and(preflightCounts())->toBe($before)
        ->and(collect(File::allFiles($this->preflightDir))->map->getPathname()->sort()->values()->all())->toBe($listing);
});

test('the plan does not turn an undeterminable requirement into a crash or a green', function () {
    preflightUndeclared(preflightPlanFixture());

    $exit = Artisan::call('lab:certify', ['package' => 'fancy-chat-ui', 'version' => '0.4.1', 'commit' => PREFLIGHT_SHA, '--plan' => true, '--json' => true]);
    $plan = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exit)->toBe(1)
        ->and($plan['run_preflight']['ready'])->toBeFalse()
        ->and($plan['run_preflight']['undetermined'])->not->toBe([]);
});

test('a plan with no required tests does not claim a run is ready', function () {
    $exit = Artisan::call('lab:certify', ['package' => 'a-package-no-test-covers', 'version' => '1.0.0', 'commit' => PREFLIGHT_SHA, '--plan' => true, '--json' => true]);
    $plan = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exit)->toBe(1)
        ->and($plan['requirements'])->toBe([])
        ->and($plan['run_preflight']['ready'])->toBeFalse();

    Artisan::call('lab:certify', ['package' => 'a-package-no-test-covers', 'version' => '1.0.0', 'commit' => PREFLIGHT_SHA, '--plan' => true]);
    expect(Artisan::output())->toContain('No required tests')->not->toContain('can start');
});

test('the template builder follows its lane, so a plain lane on that slug does not need the UI', function () {
    $test = preflightTest('template-builder-v1');

    expect(array_column((new BenchmarkCandidates)->assess($test, [['builder' => 'reference', 'reference' => 'template-v1']])['required'], 'repo'))->toBe(['fancy-template'])
        ->and(array_column((new BenchmarkCandidates)->assess($test)['required'], 'repo'))->toBe(['fancy-template', 'fancy-template-ui']);
});

test('configured lanes are what the plan assesses', function () {
    $test = preflightTest('template-quote-v1');
    $lanes = (new TestLanes)->forTest($test['id']);

    expect($lanes)->not->toBe([])
        ->and(array_column((new BenchmarkCandidates)->assess($test)['required'], 'repo'))->toContain('fancy-template');
});
