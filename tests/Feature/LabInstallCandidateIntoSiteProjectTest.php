<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\KitSite\KitSiteHost;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\NpmPackFixture;
use Tests\Support\ScopedGitFixture;
use Tests\TestCase;

/**
 * `lab:install-candidate <repo> <sha> --into=site-project` swaps a release
 * candidate into the kit site host as a PACKED TARBALL.
 *
 * Measured 2026-11-10: a git install of a kit package has no dist/ (none of
 * the 17 checked has a `prepare` script or a tracked dist/, and an actual
 * `npm install github:...#sha` of fancy-auto-common held only CHANGELOG, LICENSE,
 * README and package.json). So the candidate is cloned at the SHA, built, and
 * packed, and the tarball's integrity is recorded beside the commit.
 *
 * The tools are faked; each fake does to the clone what the real tool would.
 */
final class LabInstallCandidateIntoSiteProjectTest extends TestCase
{
    private const SHA = '0123456789abcdef0123456789abcdef01234567';

    private string $packedIntegrity;

    private string $root;

    /** @var list<list<string>> */
    private array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/kit-candidate-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->root);
        config(['lab.kit_site.root' => $this->root]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_a_candidate_is_cloned_at_the_sha_built_packed_and_recorded_with_its_integrity(): void
    {
        $this->fake(head: self::SHA, name: '@particle-academy/fancy-cms-ui');

        $this->artisan('lab:install-candidate', ['package' => 'fancy-cms-ui', 'commit' => self::SHA, '--into' => 'site-project'])
            ->expectsOutputToContain('INSTALLED @particle-academy/fancy-cms-ui at '.self::SHA.' into the site project')
            ->assertSuccessful();

        $joined = array_map(static fn (array $c): string => implode(' ', $c), $this->commands);
        $this->assertStringContainsString('init', $joined[0]);
        $this->assertStringContainsString('https://github.com/Particle-Academy/fancy-cms-ui.git', implode("\n", $joined));
        $this->assertContains('npm ci --no-audit --no-fund', $joined);
        $this->assertContains('npm run build', $joined);
        $this->assertNotEmpty(array_filter($joined, static fn (string $c): bool => str_starts_with($c, 'npm pack --json')));

        $record = (new KitSiteHost)->candidates()['fancy-cms-ui'];
        $this->assertSame('@particle-academy/fancy-cms-ui', $record['name']);
        $this->assertSame(self::SHA, $record['commit']);
        $this->assertSame($this->packedIntegrity, $record['integrity']);
        $this->assertStringEndsWith('particle-academy-fancy-cms-ui-0.14.0.tgz', $record['tarball']);
    }

    public function test_a_repo_without_a_committed_lockfile_is_installed_and_recorded_as_unlocked(): void
    {
        // react-fancy, fancy-map and fancy-code gitignore package-lock.json
        // (measured 2026-11-11): `npm ci` refuses a clone of them.
        $this->fake(head: self::SHA, name: '@particle-academy/react-fancy', lockfile: false);

        $this->artisan('lab:install-candidate', ['package' => 'react-fancy', 'commit' => self::SHA, '--into' => 'site-project'])
            ->expectsOutputToContain('no committed lockfile')
            ->assertSuccessful();

        $joined = array_map(static fn (array $c): string => implode(' ', $c), $this->commands);
        $this->assertContains('npm install --no-audit --no-fund', $joined);
        $this->assertNotContains('npm ci --no-audit --no-fund', $joined);
        $this->assertFalse((new KitSiteHost)->candidates()['react-fancy']['lockfile']);
    }

    public function test_a_repo_with_a_prepare_script_is_packed_although_its_output_precedes_the_json(): void
    {
        // react-fancy 6.26.1 added `"prepare": "npm run build"` (946875e). npm
        // pack runs prepare and writes its output to stdout BEFORE the --json
        // array (measured 2026-11-15), so decoding the whole stdout found nothing.
        $this->fake(head: self::SHA, name: '@particle-academy/react-fancy', lockfile: false,
            packPreamble: "\n> @particle-academy/react-fancy@0.14.0 prepare\n> npm run build\n\nCLI Building entry: [src/index.ts]\nESM Build success in 2300ms\n");

        $this->artisan('lab:install-candidate', ['package' => 'react-fancy', 'commit' => self::SHA, '--into' => 'site-project'])
            ->expectsOutputToContain('INSTALLED @particle-academy/react-fancy at '.self::SHA.' into the site project')
            ->assertSuccessful();

        $record = (new KitSiteHost)->candidates()['react-fancy'];
        $this->assertSame($this->packedIntegrity, $record['integrity']);
        $this->assertStringEndsWith('particle-academy-react-fancy-0.14.0.tgz', $record['tarball']);
    }

    public function test_a_commit_not_yet_pushed_can_be_packed_from_the_local_repo_and_says_so(): void
    {
        $this->fake(head: self::SHA, name: '@particle-academy/fancy-cms-ui');
        $local = dirname(base_path()).DIRECTORY_SEPARATOR.'fancy-cms-ui';

        $this->artisan('lab:install-candidate', ['package' => 'fancy-cms-ui', 'commit' => self::SHA, '--into' => 'site-project', '--source' => 'local'])
            ->expectsOutputToContain('from the local repo')
            ->assertSuccessful();

        $remote = array_values(array_filter($this->commands, static fn (array $c): bool => in_array('remote', $c, true)))[0];
        $this->assertContains($local, $remote, 'fetched from the envelope\'s own repo');
        $this->assertNotContains('https://github.com/Particle-Academy/fancy-cms-ui.git', $remote);
        $this->assertSame('local:'.$local, (new KitSiteHost)->candidates()['fancy-cms-ui']['source']);
    }

    public function test_a_clone_that_does_not_hold_the_sha_is_refused_and_nothing_is_recorded(): void
    {
        $this->fake(head: 'ffffffffffffffffffffffffffffffffffffffff', name: '@particle-academy/fancy-cms-ui');

        $this->artisan('lab:install-candidate', ['package' => 'fancy-cms-ui', 'commit' => self::SHA, '--into' => 'site-project'])
            ->expectsOutputToContain('holds ffffffff')
            ->assertFailed();

        $this->assertSame([], (new KitSiteHost)->candidates());
    }

    public function test_a_repo_that_is_not_a_kit_package_in_the_host_is_refused(): void
    {
        $this->fake(head: self::SHA, name: '@particle-academy/fancy-term-host');

        $this->artisan('lab:install-candidate', ['package' => 'fancy-term-host', 'commit' => self::SHA, '--into' => 'site-project'])
            ->expectsOutputToContain('not a package the kit site host installs')
            ->assertFailed();

        $this->assertSame([], (new KitSiteHost)->candidates());
    }

    public function test_restore_takes_the_candidate_out_of_the_site_project(): void
    {
        $this->fake(head: self::SHA, name: '@particle-academy/fancy-cms-ui');
        $this->artisan('lab:install-candidate', ['package' => 'fancy-cms-ui', 'commit' => self::SHA, '--into' => 'site-project'])->assertSuccessful();

        $this->artisan('lab:install-candidate', ['package' => 'fancy-cms-ui', '--restore' => true, '--into' => 'site-project'])
            ->expectsOutputToContain('Removed the fancy-cms-ui candidate')
            ->assertSuccessful();

        $this->assertSame([], (new KitSiteHost)->candidates());
    }

    private function fake(string $head, string $name, bool $lockfile = true, string $packPreamble = ''): void
    {
        $this->commands = [];
        Process::fake(function (PendingProcess $process) use ($head, $name, $lockfile, $packPreamble) {
            $cmd = array_values(array_map('strval', (array) $process->command));
            $this->commands[] = $cmd;
            if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
                return $metadata;
            }
            $joined = implode(' ', $cmd);

            if (in_array('--version', $cmd, true)) {
                return Process::result("11.19.1\n");
            }

            if (in_array('fetch', $cmd, true)) {
                $dir = (string) $process->path;
                File::ensureDirectoryExists($dir);
                File::put($dir.'/package.json', json_encode(['name' => $name, 'version' => '0.14.0']));
                if ($lockfile) {
                    File::put($dir.'/package-lock.json', '{"lockfileVersion":3}');
                }
            }
            if (str_contains($joined, 'rev-parse HEAD')) {
                return Process::result($head."\n");
            }
            if (str_starts_with($joined, 'npm pack --json')) {
                $destination = $cmd[array_search('--pack-destination', $cmd, true) + 1];
                File::ensureDirectoryExists($destination);
                $pack = NpmPackFixture::make($destination.'/particle-academy-'.substr($name, strlen('@particle-academy/')).'-0.14.0.tgz', $name, '0.14.0');
                $this->packedIntegrity = $pack['integrity'];

                return Process::result($packPreamble.json_encode([$pack], JSON_PRETTY_PRINT)."\n");
            }

            return Process::result('');
        });
    }
}
