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

final class SiteProjectCandidateRestoreTest extends TestCase
{
    private const REPO = 'fancy-3d-babylon';

    private const SHA = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private string $root;

    private string $oldTarball;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/site-restore-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root.'/candidates');
        config(['lab.kit_site.root' => $this->root, 'lab.kit_site.npm' => 'npm']);
        $this->oldTarball = $this->root.'/candidates/particle-academy-fancy-3d-babylon-0.2.1.tgz';
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_a_same_version_install_keeps_a_and_restore_returns_its_exact_entry_and_bytes(): void
    {
        $original = $this->baseline();
        $registry = File::get($this->root.'/candidates.json');
        $bytes = File::get($this->oldTarball);
        $this->installB();

        $this->assertSame($bytes, File::get($this->oldTarball), 'B must not overwrite A when npm versions match.');
        $current = (new KitSiteHost)->candidates()[self::REPO];
        $this->assertNotSame($this->oldTarball, $current['tarball']);
        $this->artisan('lab:install-candidate', ['package' => self::REPO, '--restore' => true, '--into' => 'site-project'])
            ->expectsOutputToContain('Restored')->assertSuccessful();

        $this->assertSame($original, (new KitSiteHost)->candidates());
        $this->assertSame($registry, File::get($this->root.'/candidates.json'));
        $this->assertSame($bytes, File::get($this->oldTarball));
        $this->assertFileExists($current['tarball'], 'Restoring a selection must not delete immutable artifact bytes.');
    }

    public function test_unknown_legacy_history_refuses_without_deleting_the_entry_or_artifact(): void
    {
        $this->baseline();
        $registry = File::get($this->root.'/candidates.json');
        $bytes = File::get($this->oldTarball);

        $this->artisan('lab:install-candidate', ['package' => self::REPO, '--restore' => true, '--into' => 'site-project'])
            ->expectsOutputToContain('history')->assertFailed();

        $this->assertSame($registry, File::get($this->root.'/candidates.json'));
        $this->assertSame($bytes, File::get($this->oldTarball));
    }

    public function test_missing_previous_bytes_refuse_without_changing_the_current_selection(): void
    {
        $this->baseline();
        $this->installB();
        $registry = File::get($this->root.'/candidates.json');
        File::delete($this->oldTarball);

        $this->artisan('lab:install-candidate', ['package' => self::REPO, '--restore' => true, '--into' => 'site-project'])
            ->assertFailed();

        $this->assertSame($registry, File::get($this->root.'/candidates.json'));
        $this->assertFileExists((new KitSiteHost)->candidates()[self::REPO]['tarball']);
    }

    public function test_altered_previous_entry_refuses_instead_of_claiming_an_exact_restore(): void
    {
        $this->baseline();
        $this->installB();
        $host = new KitSiteHost;
        $state = $host->candidates();
        $state[self::REPO]['restore']['previous']['version'] = 'tampered';
        $host->saveCandidates($state);
        $registry = File::get($this->root.'/candidates.json');

        $this->artisan('lab:install-candidate', ['package' => self::REPO, '--restore' => true, '--into' => 'site-project'])
            ->assertFailed();

        $this->assertSame($registry, File::get($this->root.'/candidates.json'));
        $this->assertFileExists($this->oldTarball);
    }

    public function test_altered_previous_artifact_refuses_without_changing_current_bytes(): void
    {
        $this->baseline();
        $this->installB();
        $registry = File::get($this->root.'/candidates.json');
        $current = (new KitSiteHost)->candidates()[self::REPO]['tarball'];
        $bytes = File::get($current);
        File::put($this->oldTarball, 'changed after history was recorded');

        $this->artisan('lab:install-candidate', ['package' => self::REPO, '--restore' => true, '--into' => 'site-project'])->assertFailed();

        $this->assertSame($registry, File::get($this->root.'/candidates.json'));
        $this->assertSame($bytes, File::get($current));
    }

    public function test_an_unverifiable_prior_artifact_refuses_before_any_build_command(): void
    {
        $this->baseline();
        File::delete($this->oldTarball);
        $registry = File::get($this->root.'/candidates.json');
        Process::fake();

        $this->artisan('lab:install-candidate', ['package' => self::REPO, 'commit' => self::SHA, '--into' => 'site-project'])->assertFailed();

        Process::assertNothingRan();
        $this->assertSame($registry, File::get($this->root.'/candidates.json'));
    }

    public function test_restore_returns_to_a_known_absent_entry_and_registry_without_deleting_the_artifact(): void
    {
        $this->installB();
        $tarball = (new KitSiteHost)->candidates()[self::REPO]['tarball'];
        $this->artisan('lab:install-candidate', ['package' => self::REPO, '--restore' => true, '--into' => 'site-project'])->assertSuccessful();

        $this->assertSame([], (new KitSiteHost)->candidates());
        $this->assertFileDoesNotExist($this->root.'/candidates.json');
        $this->assertFileExists($tarball);
    }

    public function test_noncanonical_registry_bytes_are_preserved_and_restore_refuses(): void
    {
        $this->baseline();
        $this->installB();
        File::put($this->root.'/candidates.json', json_encode((new KitSiteHost)->candidates()));
        $raw = File::get($this->root.'/candidates.json');

        $this->artisan('lab:install-candidate', ['package' => self::REPO, '--restore' => true, '--into' => 'site-project'])->assertFailed();

        $this->assertSame($raw, File::get($this->root.'/candidates.json'));
    }

    public function test_a_changed_registry_presence_marker_cannot_claim_an_exact_restore(): void
    {
        $host = new KitSiteHost;
        $host->saveCandidates([]);
        $this->installB();
        $state = $host->candidates();
        $state[self::REPO]['restore']['registry_existed'] = false;
        $host->saveCandidates($state);
        $raw = File::get($this->root.'/candidates.json');

        $this->artisan('lab:install-candidate', ['package' => self::REPO, '--restore' => true, '--into' => 'site-project'])->assertFailed();

        $this->assertSame($raw, File::get($this->root.'/candidates.json'));
        $this->assertFileExists($state[self::REPO]['tarball']);
    }

    public function test_composer_reinstalls_keep_the_prior_tree_and_its_own_restore_history(): void
    {
        $repo = 'fancy-cms';
        $this->installB($repo, 'composer');
        $host = new KitSiteHost;
        $first = $host->candidates();
        $raw = File::get($this->root.'/candidates.json');
        $path = $first[$repo]['path'];
        File::put($path.'/generated.txt', 'exact prior build output');
        $this->installB($repo, 'composer');
        $second = $host->candidates()[$repo];
        $this->assertNotSame($path, $second['path']);
        $this->assertSame('exact prior build output', File::get($path.'/generated.txt'));

        $this->artisan('lab:install-candidate', ['package' => $repo, '--restore' => true, '--into' => 'site-project'])->assertSuccessful();
        $this->assertSame($first, $host->candidates());
        $this->assertSame($raw, File::get($this->root.'/candidates.json'));
        $this->assertSame('exact prior build output', File::get($path.'/generated.txt'));
        $this->assertDirectoryExists($second['path']);
        $this->artisan('lab:install-candidate', ['package' => $repo, '--restore' => true, '--into' => 'site-project'])->assertSuccessful();
        $this->assertFileDoesNotExist($this->root.'/candidates.json');
        $this->assertDirectoryExists($path);
    }

    public function test_starter_reinstalls_preserve_the_exact_prior_clone_and_entry(): void
    {
        $repo = KitSiteHost::STARTER_REPO;
        $this->installB($repo, 'starter');
        $host = new KitSiteHost;
        $first = $host->candidates();
        $clone = $first[$repo]['clone'];
        $config = File::get($clone.'/config');
        File::put($clone.'/audit-note.txt', 'exact prior clone bytes');
        $this->installB($repo, 'starter');
        $second = $host->candidates()[$repo];
        $this->assertNotSame($clone, $second['clone']);
        $this->assertSame($config, File::get($clone.'/config'));
        $this->assertSame('exact prior clone bytes', File::get($clone.'/audit-note.txt'));

        $this->artisan('lab:install-candidate', ['package' => $repo, '--restore' => true, '--into' => 'site-project'])->assertSuccessful();
        $this->assertSame($first, $host->candidates());
        $this->assertSame($config, File::get($clone.'/config'));
        $this->assertSame('exact prior clone bytes', File::get($clone.'/audit-note.txt'));
        $this->assertDirectoryExists($second['clone']);
    }

    public function test_a_concurrent_registry_write_during_build_is_preserved_instead_of_overwritten(): void
    {
        $this->baseline();
        $this->fakeBuild(self::REPO, 'npm', function (): void {
            $host = new KitSiteHost;
            $state = $host->candidates();
            $state['react-fancy']['notes'] = 'another producer wrote this';
            $host->saveCandidates($state);
        });

        $this->artisan('lab:install-candidate', ['package' => self::REPO, 'commit' => self::SHA, '--into' => 'site-project'])->assertFailed();

        $state = (new KitSiteHost)->candidates();
        $this->assertSame('another producer wrote this', $state['react-fancy']['notes']);
        $this->assertSame(str_repeat('a', 40), $state[self::REPO]['commit']);
        $this->assertSame('exact pre-existing tarball A', File::get($this->oldTarball));
    }

    private function baseline(): array
    {
        File::put($this->oldTarball, 'exact pre-existing tarball A');
        File::put($this->root.'/candidates/peer.tgz', 'peer bytes');
        $state = [
            self::REPO => ['name' => '@particle-academy/fancy-3d-babylon', 'commit' => str_repeat('a', 40),
                'tarball' => $this->oldTarball, 'integrity' => 'sha512-'.base64_encode(hash('sha512', 'exact pre-existing tarball A', true)),
                'version' => '0.2.1', 'lockfile' => false, 'source' => 'local:baseline', 'notes' => ['keep' => 'all prior metadata']],
            'react-fancy' => ['name' => '@particle-academy/react-fancy', 'commit' => str_repeat('c', 40),
                'tarball' => $this->root.'/candidates/peer.tgz', 'integrity' => 'sha512-peer', 'version' => '6.31.0'],
        ];
        $host = new KitSiteHost;
        $host->saveCandidates($state);

        return $host->candidates();
    }

    private function installB(string $repo = self::REPO, string $kind = 'npm'): void
    {
        $this->fakeBuild($repo, $kind);
        $this->artisan('lab:install-candidate', ['package' => $repo, 'commit' => self::SHA, '--into' => 'site-project'])->assertSuccessful();
    }

    private function fakeBuild(string $repo, string $kind, ?\Closure $afterPack = null): void
    {
        Process::fake(function (PendingProcess $process) use ($repo, $kind, $afterPack) {
            if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
                return $metadata;
            }
            $command = array_values(array_map('strval', (array) $process->command));
            if (in_array('--version', $command, true)) {
                return Process::result("11.19.1\n");
            }
            if (in_array('fetch', $command, true)) {
                if ($kind === 'composer') {
                    File::put($process->path.'/composer.json', json_encode(['name' => 'particle-academy/'.$repo]));
                    File::put($process->path.'/CHANGELOG.md', "# Changelog\n\n## 0.2.1\n");
                    File::put($process->path.'/source.php', '<?php /* candidate source fixture */');
                } elseif ($kind === 'npm') {
                    File::put($process->path.'/package.json', json_encode(['name' => '@particle-academy/'.$repo, 'version' => '0.2.1']));
                    File::put($process->path.'/package-lock.json', '{"lockfileVersion":3}');
                }
            }
            if (in_array('rev-parse', $command, true)) {
                return Process::result(self::SHA."\n");
            }
            if (str_contains(implode(' ', $command), ':composer.json')) {
                return Process::result(json_encode(['name' => KitSiteHost::STARTER_NAME]));
            }
            if (str_contains(implode(' ', $command), ':CHANGELOG.md')) {
                return Process::result("# Changelog\n\n## 1.1.126\n");
            }
            if (in_array('pack', $command, true)) {
                $destination = $command[array_search('--pack-destination', $command, true) + 1];
                File::ensureDirectoryExists($destination);
                $filename = 'particle-academy-fancy-3d-babylon-0.2.1.tgz';
                $pack = NpmPackFixture::make($destination.'/'.$filename, '@particle-academy/fancy-3d-babylon', '0.2.1', ['candidate.txt' => 'new tarball B']);
                $afterPack?->__invoke();

                return Process::result(json_encode([$pack]));
            }

            return Process::result('');
        });
    }
}
