<?php

declare(strict_types=1);

use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitSiteHost;
use App\Lab\KitSite\LoadedClasses;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Support\ScopedGitFixture;
use Tests\TestCase;

/*
 * The golden kit host IS the starter kit (particle-academy/fancy-starter-kit) at
 * a commit, with the whole kit and the lab's overlay on top. A run that served
 * it ran the starter kit's own code, so the starter kit is credited in `used`,
 * at the commit the host was BUILT from, exactly when the run measured one of
 * the starter kit's own classes loading: the same evidence rule as every other
 * package (a lockfile entry is a claim, executed code is evidence).
 *
 * A candidate starter commit is swapped in by `lab:install-candidate
 * fancy-starter-kit <sha> --into=site-project`, and the next host is built from
 * it; `--restore` puts back the configured checkout's HEAD.
 */

uses(TestCase::class);

const STARTER_SHA = '9886357b39de6710e6f90b021742189f5b6bce67';
const OTHER_SHA = 'dddddddddddddddddddddddddddddddddddddddd';

beforeEach(function () {
    $this->dir = storage_path('framework/testing/starter-host-'.bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($this->dir.'/app/Http/Middleware');
    File::ensureDirectoryExists($this->dir.'/app/Providers');
    File::ensureDirectoryExists($this->dir.'/app/KitSite');
    File::ensureDirectoryExists($this->dir.'/vendor/composer');
    File::put($this->dir.'/app/Http/Middleware/HandleInertiaRequests.php', '<?php');
    File::put($this->dir.'/app/Providers/AppServiceProvider.php', '<?php');
    File::put($this->dir.'/app/KitSite/SiteController.php', '<?php');
    File::put($this->dir.'/composer.json', json_encode([
        'name' => 'particle-academy/fancy-starter-kit',
        'autoload' => ['psr-4' => ['App\\' => 'app/', 'Database\\Seeders\\' => 'database/seeders/']],
    ]));
    $seo = ['name' => 'particle-academy/fancy-seo', 'version' => 'v0.9.0',
        'source' => ['type' => 'git', 'url' => 'https://github.com/Particle-Academy/fancy-seo.git', 'reference' => OTHER_SHA],
        'autoload' => ['psr-4' => ['FancySeo\\' => 'src/']]];
    File::put($this->dir.'/composer.lock', json_encode(['packages' => [$seo]]));
    File::put($this->dir.'/vendor/composer/installed.json', json_encode(['packages' => [$seo]]));
    File::put($this->dir.'/.kit-host.json', json_encode([
        'key' => 'abc', 'starter_commit' => STARTER_SHA, 'starter_version' => '1.1.126',
        'overlay' => ['app/KitSite/SiteController.php', 'routes/web.php'],
    ]));
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

function starterClassLog(string $dir, array $classes): string
{
    File::put($dir.'/classes.log', implode("\n", $classes)."\n");

    return $dir.'/classes.log';
}

test('a kit host records the starter kit\'s own namespaces as well as the first-party packages\'', function () {
    expect(LoadedClasses::prefixes($this->dir))->toBe(['Database\\Seeders\\', 'FancySeo\\', 'App\\']);
});

test('a project that is not a kit host records only first-party package namespaces', function () {
    File::delete($this->dir.'/.kit-host.json');

    expect(LoadedClasses::prefixes($this->dir))->toBe(['FancySeo\\']);
});

test('the starter kit loaded when one of its own classes ran, and the overlay\'s classes are not its', function () {
    $log = starterClassLog($this->dir, [
        'App\\Http\\Middleware\\HandleInertiaRequests',
        'App\\KitSite\\SiteController',
        'FancySeo\\Head',
    ]);

    $result = LoadedClasses::packages($this->dir, $log);

    expect($result['loaded'])->toBe(['particle-academy/fancy-seo', 'particle-academy/fancy-starter-kit']);
});

test('only the lab overlay\'s classes or the starter\'s providers loading is not the starter kit running', function () {
    $log = starterClassLog($this->dir, [
        'App\\KitSite\\SiteController',
        'App\\Providers\\AppServiceProvider',
    ]);

    $result = LoadedClasses::packages($this->dir, $log);

    expect($result['loaded'])->toBe([])
        ->and($result['booted_only'])->toBe(['particle-academy/fancy-starter-kit']);
});

test('a host with no recorded overlay never credits the starter kit', function () {
    // A golden built before the overlay list was recorded cannot tell the
    // starter's classes from the lab's, so it credits nothing.
    File::put($this->dir.'/.kit-host.json', json_encode(['starter_commit' => STARTER_SHA]));
    $log = starterClassLog($this->dir, ['App\\Http\\Middleware\\HandleInertiaRequests']);

    expect(LoadedClasses::packages($this->dir, $log)['loaded'])->toBe([]);
});

test('a loaded starter kit is used at the commit the host was built from', function () {
    $usage = UsedPackages::projectUsage($this->dir, ['particle-academy/fancy-starter-kit']);
    $byRepo = array_column($usage['used'], null, 'repo');

    expect($byRepo)->toHaveKey('fancy-starter-kit')
        ->and($byRepo['fancy-starter-kit'])->toBe([
            'repo' => 'fancy-starter-kit',
            'name' => 'particle-academy/fancy-starter-kit',
            'ecosystem' => 'packagist',
            'version' => '1.1.126',
            'reference' => STARTER_SHA,
        ]);
});

test('a starter kit that never loaded is listed as installed but not loaded', function () {
    $usage = UsedPackages::projectUsage($this->dir, []);

    expect(array_column($usage['used'], 'repo'))->not->toContain('fancy-starter-kit')
        ->and(array_column($usage['installed_not_loaded'], 'repo'))->toContain('fancy-starter-kit');
});

test('a host built from a starter commit other than its recorded candidate fails closed', function () {
    File::put($this->dir.'/lab-candidates.json', json_encode(['fancy-starter-kit' => [
        'name' => 'particle-academy/fancy-starter-kit', 'kind' => 'starter', 'commit' => OTHER_SHA,
    ]]));

    UsedPackages::projectUsage($this->dir, ['particle-academy/fancy-starter-kit']);
})->throws(RuntimeException::class, 'fancy-starter-kit');

test('a project whose composer.json is not the starter kit credits no starter kit', function () {
    File::put($this->dir.'/composer.json', json_encode(['name' => 'acme/site', 'autoload' => ['psr-4' => ['App\\' => 'app/']]]));

    $usage = UsedPackages::projectUsage($this->dir, ['particle-academy/fancy-starter-kit']);

    expect(array_column([...$usage['used'], ...$usage['installed_not_loaded']], 'repo'))->not->toContain('fancy-starter-kit');
});

// ------------------------------------------------------------ the host's starter

function starterGit(string $repo, array $args): string
{
    $p = new SymfonyProcess(['git', '-C', $repo, ...$args]);
    $p->mustRun();

    return trim($p->getOutput());
}

function starterRepo(string $dir, string $version): string
{
    File::ensureDirectoryExists($dir);
    starterGit($dir, ['init', '--quiet']);
    starterGit($dir, ['config', 'user.email', 'lab@example.com']);
    starterGit($dir, ['config', 'user.name', 'lab']);
    starterGit($dir, ['config', 'commit.gpgsign', 'false']);
    File::put($dir.'/composer.lock', '{"v":"'.$version.'"}');
    File::put($dir.'/package-lock.json', '{"v":"'.$version.'"}');
    File::put($dir.'/composer.json', json_encode(['name' => 'particle-academy/fancy-starter-kit']));
    File::put($dir.'/CHANGELOG.md', "# Changelog\n\n## {$version} — 2026-11-12\n\n## 1.0.0 — 2026-01-01\n");
    starterGit($dir, ['add', '-A']);
    starterGit($dir, ['commit', '--quiet', '-m', 'v'.$version]);

    return starterGit($dir, ['rev-parse', 'HEAD']);
}

test('the host is built from the configured starter checkout\'s HEAD when no candidate is installed', function () {
    $root = $this->dir.'/kit-root';
    $pinned = starterRepo($this->dir.'/starter', '1.1.124');
    config(['lab.kit_site.root' => $root, 'lab.kit_site.starter' => $this->dir.'/starter']);

    $starter = (new KitSiteHost)->starter();

    expect($starter['commit'])->toBe($pinned)
        ->and($starter['version'])->toBe('1.1.124')
        ->and($starter['candidate'])->toBeFalse();
});

test('an installed starter candidate is what the host is built from, and it changes the host key', function () {
    $root = $this->dir.'/kit-root';
    starterRepo($this->dir.'/starter', '1.1.124');
    $candidate = starterRepo($this->dir.'/candidate', '1.1.126');
    config(['lab.kit_site.root' => $root, 'lab.kit_site.starter' => $this->dir.'/starter']);
    $host = new KitSiteHost;
    $before = $host->key();

    $host->saveCandidates(['fancy-starter-kit' => ['name' => 'particle-academy/fancy-starter-kit', 'kind' => 'starter',
        'commit' => $candidate, 'clone' => $this->dir.'/candidate', 'source' => 'local:'.$this->dir.'/candidate']]);
    $starter = $host->starter();

    expect($starter['commit'])->toBe($candidate)
        ->and($starter['repo'])->toBe($this->dir.'/candidate')
        ->and($starter['version'])->toBe('1.1.126')
        ->and($starter['candidate'])->toBeTrue()
        ->and($host->key())->not->toBe($before)
        ->and($host->npmCandidates())->toBe([]);
});

// ------------------------------------------------------------ a candidate with no tarball

function starterAndNpmCandidates(string $root): KitSiteHost
{
    config(['lab.kit_site.root' => $root]);
    $host = new KitSiteHost;
    $host->saveCandidates([
        // The starter record has no tarball and no integrity, by design.
        'fancy-starter-kit' => ['name' => 'particle-academy/fancy-starter-kit', 'kind' => 'starter', 'commit' => STARTER_SHA,
            'clone' => $root.'/candidates/starter/fancy-starter-kit-9886357b39de.git', 'version' => '1.1.126', 'source' => 'github'],
        'react-fancy' => ['name' => '@particle-academy/react-fancy', 'commit' => OTHER_SHA, 'tarball' => $root.'/candidates/react-fancy.tgz',
            'integrity' => 'sha512-eA==', 'version' => '6.21.0', 'lockfile' => false, 'source' => 'github'],
    ]);

    return $host;
}

test('the host build installs every npm candidate and never reads a tarball from the starter candidate', function () {
    $host = starterAndNpmCandidates($this->dir.'/kit-root');

    expect($host->candidateInstalls('npm'))->toBe([
        'react-fancy' => ['npm', 'install', '--no-audit', '--no-fund', $this->dir.'/kit-root/candidates/react-fancy.tgz'],
    ]);
});

test('a starter record that lost its kind is still never installed as a tarball', function () {
    $host = starterAndNpmCandidates($this->dir.'/kit-root');
    $state = $host->candidates();
    unset($state['fancy-starter-kit']['kind']);
    $host->saveCandidates($state);

    expect(array_keys($host->candidateInstalls('npm')))->toBe(['react-fancy']);
});

test('an npm candidate record with no tarball fails with a fix, not an undefined key', function () {
    $host = starterAndNpmCandidates($this->dir.'/kit-root');
    $state = $host->candidates();
    unset($state['react-fancy']['tarball']);
    $host->saveCandidates($state);

    $host->candidateInstalls('npm');
})->throws(RuntimeException::class, 'lab:install-candidate react-fancy --restore --into=site-project');

test('--list shows a starter candidate beside npm candidates', function () {
    starterAndNpmCandidates($this->dir.'/kit-root');

    $this->artisan('lab:install-candidate', ['package' => 'fancy-starter-kit', '--list' => true, '--into' => 'site-project'])
        ->expectsOutputToContain('(the host is built from it)')
        ->expectsOutputToContain('sha512-eA==')
        ->assertSuccessful();
});

test('unknown npm or starter restore history preserves both candidates', function () {
    $host = starterAndNpmCandidates($this->dir.'/kit-root');
    $state = $host->candidates();

    $this->artisan('lab:install-candidate', ['package' => 'react-fancy', '--restore' => true, '--into' => 'site-project'])->assertFailed();
    expect($host->candidates())->toBe($state);

    $this->artisan('lab:install-candidate', ['package' => 'fancy-starter-kit', '--restore' => true, '--into' => 'site-project'])->assertFailed();
    expect($host->candidates())->toBe($state);
});

// ------------------------------------------------------------ lab:install-candidate

function fakeStarterTools(object $t, string $head, string $name = 'particle-academy/fancy-starter-kit'): void
{
    $t->commands = [];
    Process::fake(function (PendingProcess $process) use ($t, $head, $name) {
        $cmd = array_values(array_map('strval', (array) $process->command));
        $t->commands[] = $cmd;
        if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
            return $metadata;
        }
        $joined = implode(' ', $cmd);

        if (in_array('fetch', $cmd, true)) {
            File::ensureDirectoryExists((string) $process->path);
        }
        if (str_contains($joined, 'rev-parse --verify')) {
            return Process::result($head."\n");
        }
        if (str_contains($joined, ':composer.json')) {
            return Process::result(json_encode(['name' => $name]));
        }
        if (str_contains($joined, ':CHANGELOG.md')) {
            return Process::result("# Changelog\n\n## 1.1.126 — 2026-11-12\n");
        }

        return Process::result('');
    });
}

test('a starter-kit candidate is cloned, verified at the sha and recorded for the host to build from', function () {
    config(['lab.kit_site.root' => $this->dir.'/kit-root']);
    fakeStarterTools($this, STARTER_SHA);
    $local = dirname(base_path()).DIRECTORY_SEPARATOR.'fancy-starter-kit';

    $this->artisan('lab:install-candidate', ['package' => 'fancy-starter-kit', 'commit' => STARTER_SHA, '--into' => 'site-project', '--source' => 'local'])
        ->expectsOutputToContain('The next kit host is built from fancy-starter-kit at '.STARTER_SHA)
        ->assertSuccessful();

    expect($this->commands[0])->toContain('init');
    $remote = array_values(array_filter($this->commands, static fn (array $c): bool => in_array('remote', $c, true)))[0];
    expect($remote)->toContain($local);
    expect(array_filter($this->commands, static fn (array $c): bool => ($c[0] ?? null) === (string) config('lab.kit_site.npm')))->toBe([]);

    $record = (new KitSiteHost)->candidates()['fancy-starter-kit'];
    expect($record['kind'])->toBe('starter')
        ->and($record['name'])->toBe('particle-academy/fancy-starter-kit')
        ->and($record['commit'])->toBe(STARTER_SHA)
        ->and($record['version'])->toBe('1.1.126')
        ->and($record['source'])->toBe('local:'.$local)
        ->and(is_dir($record['clone']))->toBeTrue();
});

test('a starter-kit candidate whose clone does not hold the sha is refused and nothing is recorded', function () {
    config(['lab.kit_site.root' => $this->dir.'/kit-root']);
    fakeStarterTools($this, OTHER_SHA);

    $this->artisan('lab:install-candidate', ['package' => 'fancy-starter-kit', 'commit' => STARTER_SHA, '--into' => 'site-project'])
        ->expectsOutputToContain('holds '.OTHER_SHA)
        ->assertFailed();

    expect((new KitSiteHost)->candidates())->toBe([]);
});

test('a starter-kit candidate that is not the starter kit is refused', function () {
    config(['lab.kit_site.root' => $this->dir.'/kit-root']);
    fakeStarterTools($this, STARTER_SHA, 'acme/not-the-kit');

    $this->artisan('lab:install-candidate', ['package' => 'fancy-starter-kit', 'commit' => STARTER_SHA, '--into' => 'site-project'])
        ->expectsOutputToContain('not particle-academy/fancy-starter-kit')
        ->assertFailed();

    expect((new KitSiteHost)->candidates())->toBe([]);
});

test('restoring the starter-kit selection puts the configured checkout back and retains its clone', function () {
    config(['lab.kit_site.root' => $this->dir.'/kit-root']);
    fakeStarterTools($this, STARTER_SHA);
    $this->artisan('lab:install-candidate', ['package' => 'fancy-starter-kit', 'commit' => STARTER_SHA, '--into' => 'site-project'])->assertSuccessful();
    $clone = (new KitSiteHost)->candidates()['fancy-starter-kit']['clone'];

    $this->artisan('lab:install-candidate', ['package' => 'fancy-starter-kit', '--restore' => true, '--into' => 'site-project'])
        ->expectsOutputToContain('Removed the fancy-starter-kit candidate')
        ->assertSuccessful();

    expect((new KitSiteHost)->candidates())->toBe([])
        ->and(is_dir($clone))->toBeTrue();
});
