<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\UsedPackages;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

/**
 * What a generated project used is what LOADED, not what was installed
 * (.ai/plans/lab-full-kit-site-benchmark.md, section 3): its lockfiles
 * intersected with the packages whose code ran, each at its resolved commit.
 * Locked packages that never loaded are listed apart, so the gap stays visible.
 */
final class UsedPackagesTest extends TestCase
{
    private const A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const C = 'cccccccccccccccccccccccccccccccccccccccc';

    private const INTEGRITY = 'sha512-Y2FuZGlkYXRl';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/site-project-'.bin2hex(random_bytes(4)));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_a_project_used_exactly_the_locked_packages_that_loaded_at_their_commits(): void
    {
        $this->project();

        $usage = UsedPackages::projectUsage($this->dir, [
            '@particle-academy/fancy-cms-ui', '@particle-academy/react-fancy', '@particle-academy/fancy-file-commons', 'particle-academy/fancy-seo',
        ]);
        $byRepo = array_column($usage['used'], null, 'repo');

        $this->assertSame(['fancy-cms-ui', 'fancy-file-commons', 'fancy-seo', 'react-fancy'], array_keys($this->sorted($byRepo)));
        $this->assertSame(self::A, $byRepo['fancy-cms-ui']['reference'], 'a candidate tarball: the commit its record names, its integrity matching the lock');
        $this->assertSame(self::B, $byRepo['react-fancy']['reference'], 'registry install with a gitHead in its manifest');
        $this->assertNull($byRepo['fancy-file-commons']['reference'], 'a registry install with no commit counts, but can never certify');
        $this->assertSame(self::C, $byRepo['fancy-seo']['reference']);
        $this->assertSame('packagist', $byRepo['fancy-seo']['ecosystem']);

        // Installed, never loaded: listed apart, never in `used`.
        $this->assertSame(['fancy-echarts', 'holy-sheet-js', 'laravel-fms'], array_column($usage['installed_not_loaded'], 'repo'));
        // Third-party packages appear in neither list.
        $this->assertNotContains('react', [...array_column($usage['used'], 'name'), ...array_column($usage['installed_not_loaded'], 'name')]);
    }

    public function test_from_project_is_the_intersection_and_never_the_closure(): void
    {
        $this->project();

        // react-fancy is a dependency of fancy-cms-ui in the lock, but did not
        // load: the old closure would have credited it.
        $used = UsedPackages::fromProject($this->dir, ['@particle-academy/fancy-cms-ui']);

        $this->assertSame(['fancy-cms-ui'], array_column($used, 'repo'));
    }

    public function test_nothing_measured_as_loaded_means_nothing_used(): void
    {
        $this->project();

        $this->assertSame([], UsedPackages::fromProject($this->dir, []));
        $this->assertSame([], UsedPackages::fromProject($this->dir, null), 'no loaded set is not a licence to credit the lockfile');
    }

    public function test_a_loaded_package_whose_lock_entry_disagrees_with_what_is_installed_fails_closed(): void
    {
        $this->project();
        // Installed react-fancy is not the version the lock names.
        File::put($this->dir.'/node_modules/@particle-academy/react-fancy/package.json', json_encode([
            'name' => '@particle-academy/react-fancy', 'version' => '6.9.0', 'gitHead' => self::B,
        ]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('react-fancy');
        UsedPackages::projectUsage($this->dir, ['@particle-academy/react-fancy']);
    }

    public function test_a_candidate_whose_tarball_integrity_does_not_match_its_record_fails_closed(): void
    {
        $this->project();
        File::put($this->dir.'/lab-candidates.json', json_encode(['fancy-cms-ui' => [
            'name' => '@particle-academy/fancy-cms-ui', 'commit' => self::A, 'integrity' => 'sha512-c29tZXRoaW5nZWxzZQ==',
        ]]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('fancy-cms-ui');
        UsedPackages::projectUsage($this->dir, ['@particle-academy/fancy-cms-ui']);
    }

    public function test_a_composer_package_whose_lock_and_install_disagree_fails_closed(): void
    {
        $this->project();
        File::put($this->dir.'/vendor/composer/installed.json', json_encode(['packages' => [
            ['name' => 'particle-academy/fancy-seo', 'version' => 'v0.9.0', 'source' => ['reference' => self::A]],
        ]]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('fancy-seo');
        UsedPackages::projectUsage($this->dir, ['particle-academy/fancy-seo']);
    }

    public function test_a_loaded_package_the_lock_names_but_nothing_installed_fails_closed(): void
    {
        $this->project();
        File::deleteDirectory($this->dir.'/node_modules/@particle-academy/fancy-file-commons');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('fancy-file-commons');
        UsedPackages::projectUsage($this->dir, ['@particle-academy/fancy-file-commons']);
    }

    public function test_a_project_with_no_lockfiles_used_nothing(): void
    {
        File::ensureDirectoryExists($this->dir);

        $this->assertSame(['used' => [], 'installed_not_loaded' => []], UsedPackages::projectUsage($this->dir, ['@particle-academy/react-fancy']));
    }

    private function sorted(array $a): array
    {
        ksort($a);

        return $a;
    }

    private function project(): void
    {
        File::ensureDirectoryExists($this->dir.'/node_modules/@particle-academy/react-fancy');
        File::ensureDirectoryExists($this->dir.'/node_modules/@particle-academy/holy-sheet');
        File::ensureDirectoryExists($this->dir.'/vendor/composer');

        $lock = ['packages' => [
            '' => ['name' => 'site'],
            'node_modules/@particle-academy/fancy-cms-ui' => [
                'version' => '0.14.0',
                'resolved' => 'file:../candidates/particle-academy-fancy-cms-ui-0.14.0.tgz',
                'integrity' => self::INTEGRITY,
                'dependencies' => ['@particle-academy/react-fancy' => '>=6 <8', 'react' => '^19'],
            ],
            'node_modules/@particle-academy/react-fancy' => [
                'version' => '6.8.0',
                'resolved' => 'https://registry.npmjs.org/@particle-academy/react-fancy/-/react-fancy-6.8.0.tgz',
                'dependencies' => ['@particle-academy/fancy-file-commons' => '>=0.1 <2'],
            ],
            'node_modules/@particle-academy/fancy-file-commons' => ['version' => '0.3.0', 'resolved' => 'https://registry.npmjs.org/x.tgz'],
            'node_modules/@particle-academy/holy-sheet' => ['version' => '2.15.0', 'resolved' => 'https://registry.npmjs.org/y.tgz'],
            'node_modules/@particle-academy/fancy-echarts' => ['version' => '6.1.0', 'resolved' => 'https://registry.npmjs.org/z.tgz'],
            'node_modules/react' => ['version' => '19.0.0'],
        ]];
        File::put($this->dir.'/package-lock.json', json_encode($lock));
        File::put($this->dir.'/lab-candidates.json', json_encode(['fancy-cms-ui' => [
            'name' => '@particle-academy/fancy-cms-ui', 'commit' => self::A, 'integrity' => self::INTEGRITY,
        ]]));

        File::put($this->dir.'/node_modules/@particle-academy/react-fancy/package.json', json_encode([
            'name' => '@particle-academy/react-fancy', 'version' => '6.8.0', 'gitHead' => self::B,
            'repository' => ['type' => 'git', 'url' => 'git+https://github.com/Particle-Academy/react-fancy.git'],
        ]));
        File::put($this->dir.'/node_modules/@particle-academy/holy-sheet/package.json', json_encode([
            'name' => '@particle-academy/holy-sheet', 'version' => '2.15.0', 'repository' => 'https://github.com/Particle-Academy/holy-sheet-js',
        ]));
        foreach (['fancy-cms-ui' => '0.14.0', 'fancy-file-commons' => '0.3.0', 'fancy-echarts' => '6.1.0'] as $short => $version) {
            File::ensureDirectoryExists($this->dir.'/node_modules/@particle-academy/'.$short);
            File::put($this->dir.'/node_modules/@particle-academy/'.$short.'/package.json', json_encode(['name' => '@particle-academy/'.$short, 'version' => $version]));
        }

        $seo = ['name' => 'particle-academy/fancy-seo', 'version' => 'v0.9.0',
            'source' => ['type' => 'git', 'url' => 'https://github.com/Particle-Academy/fancy-seo.git', 'reference' => self::C],
            'autoload' => ['psr-4' => ['FancySeo\\' => 'src/']]];
        $fms = ['name' => 'particle-academy/laravel-fms', 'version' => 'v1.0.0',
            'source' => ['type' => 'git', 'url' => 'https://github.com/Particle-Academy/laravel-fms.git', 'reference' => self::A],
            'autoload' => ['psr-4' => ['ParticleAcademy\\Fms\\' => 'src/']]];
        File::put($this->dir.'/composer.lock', json_encode(['packages' => [$seo, $fms]]));
        File::put($this->dir.'/vendor/composer/installed.json', json_encode(['packages' => [$seo, $fms]]));
    }

    /**
     * A Composer candidate in a kit host (`lab:install-candidate fancy-cms <sha>
     * --into=site-project`): installed from a path repository, so the lock has
     * a `path` dist and no source. Run 312 (2026-11-12) failed closed on every
     * lane because this shape was read as "vendor holds nothing".
     */
    private function pathCandidate(string $installedReference, ?string $recordedPath = null): void
    {
        $tree = 'C:/fixture/lab/kit-site/candidates/composer/fancy-cms-'.substr(self::A, 0, 12);
        $cms = ['name' => 'particle-academy/fancy-cms', 'version' => 'dev-lab-candidate', 'dist' => ['type' => 'path', 'url' => $tree, 'reference' => 'd1d1d1']];
        File::ensureDirectoryExists($this->dir.'/vendor/composer');
        File::put($this->dir.'/composer.lock', json_encode(['packages' => [$cms]]));
        File::put($this->dir.'/vendor/composer/installed.json', json_encode(['packages' => [['dist' => ['type' => 'path', 'url' => $tree, 'reference' => $installedReference]] + $cms]]));
        File::put($this->dir.'/lab-candidates.json', json_encode(['fancy-cms' => ['name' => 'particle-academy/fancy-cms', 'kind' => 'composer', 'commit' => self::A,
            'path' => $recordedPath ?? str_replace('/', '\\', $tree), 'version' => '0.8.1', 'source' => 'local:repos/fancy-cms']]));
    }

    public function test_a_composer_candidate_from_a_path_repository_is_used_at_its_recorded_commit(): void
    {
        $this->pathCandidate('d1d1d1');

        $used = UsedPackages::fromProject($this->dir, ['particle-academy/fancy-cms']);

        $this->assertSame([['repo' => 'fancy-cms', 'name' => 'particle-academy/fancy-cms', 'ecosystem' => 'packagist', 'version' => 'dev-lab-candidate', 'reference' => self::A]],
            array_map(static fn (array $e): array => array_intersect_key($e, array_flip(['repo', 'name', 'ecosystem', 'version', 'reference'])), $used));
    }

    public function test_a_path_install_that_is_not_the_recorded_candidate_fails_closed(): void
    {
        $this->pathCandidate('d1d1d1', 'C:/fixture/elsewhere');

        $this->expectException(RuntimeException::class);
        UsedPackages::projectUsage($this->dir, ['particle-academy/fancy-cms']);
    }

    public function test_a_path_install_whose_vendor_tree_differs_from_the_lock_fails_closed(): void
    {
        $this->pathCandidate('e2e2e2');

        $this->expectException(RuntimeException::class);
        UsedPackages::projectUsage($this->dir, ['particle-academy/fancy-cms']);
    }
}
