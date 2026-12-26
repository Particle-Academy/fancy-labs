<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\SafePaths;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Tests\TestCase;

/** A version range is not an installed state, including Composer's generated metadata. */
final class ComposerExactRestoreTest extends TestCase
{
    private const A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const RELEASE = '1111111111111111111111111111111111111111';

    private const NEW_RELEASE = '2222222222222222222222222222222222222222';

    private string $root;

    private string $base;

    private array $commands = [];

    private bool $failInstall = false;

    private bool $wrongReference = false;

    private int $generation = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/composer-exact-'.bin2hex(random_bytes(5)));
        $this->base = $this->root.'/lab';
        File::ensureDirectoryExists($this->base.'/vendor/composer');
        File::ensureDirectoryExists($this->base.'/vendor/particle-academy/holy-sheet/src');
        File::put($this->root.'/state.json', "{}\n");
        config(['lab.certify.candidates' => $this->root.'/state.json']);
        $this->installed(self::RELEASE, '^1.0', '1.0.0');
        Process::fake(function (PendingProcess $process) {
            $cmd = array_values((array) $process->command);
            $this->commands[] = $cmd;
            $constraint = (string) end($cmd);
            $isCandidate = preg_match('/#([0-9a-f]{40})/', $constraint, $match) === 1;
            $reference = $isCandidate ? ($this->wrongReference ? self::B : $match[1]) : self::NEW_RELEASE;
            // A fresh resolve rewrites both code and autoload metadata, even
            // when the old range still resolves to a compatible release.
            $this->installed($reference, substr($constraint, strpos($constraint, ':') + 1), $isCandidate ? 'dev-main' : '1.1.0', substr($constraint, 0, strpos($constraint, ':')));

            return $this->failInstall ? Process::result('', 'deliberate Composer failure', 1) : Process::result('');
        });
    }

    protected function tearDown(): void
    {
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public function test_restore_returns_exact_release_files_and_all_composer_metadata_without_resolving(): void
    {
        $baseline = $this->dependencyState();
        $installer = new CandidateInstaller($this->base);
        $installer->install('holy-sheet', self::A);
        $commands = $this->commands;
        $installer->restore('holy-sheet');
        $this->assertSame($baseline, $this->dependencyState(), 'Neither regenerated autoload bytes nor a newer compatible release are an exact restore.');
        $this->assertSame($commands, $this->commands, 'Restore must not run Composer.');
        $this->assertSame([], $installer->state());
        $this->assertSame("{}\n", File::get($this->root.'/state.json'));
    }

    public function test_nested_candidates_restore_the_exact_predecessor_entry_then_the_release(): void
    {
        $installer = new CandidateInstaller($this->base);
        $release = $this->dependencyState();
        $installer->install('holy-sheet', self::A);
        $a = $installer->state()['holy-sheet'];
        $stateA = File::get($this->root.'/state.json');
        $bytesA = $this->dependencyState();
        $installer->install('holy-sheet', self::B);
        $commands = $this->commands;
        $installer->restore('holy-sheet');
        $this->assertSame($a, $installer->state()['holy-sheet']);
        $this->assertSame($stateA, File::get($this->root.'/state.json'));
        $this->assertSame($bytesA, $this->dependencyState());
        $installer->restore('holy-sheet');
        $this->assertSame($release, $this->dependencyState());
        $this->assertSame($commands, $this->commands);
    }

    public function test_internal_file_links_survive_candidate_snapshot_and_exact_restore(): void
    {
        $package = $this->base.'/vendor/particle-academy/holy-sheet';
        File::put($package.'/AGENTS.md', 'Original agent instructions');
        // Spaces, apostrophes, shell metacharacters and Unicode remain data.
        $other = "Guide's & résumé.md";
        File::put($package.'/'.$other, 'Original second target');
        File::ensureDirectoryExists($package.'/docs');
        $links = ['CLAUDE.md' => 'AGENTS.md', 'GUIDE.md' => $other,
            'NESTED.md' => 'docs'.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'AGENTS.md'];
        foreach ($links as $name => $target) {
            $this->fileLink($target, $package.'/'.$name);
        }
        $baseline = $this->dependencyState();
        $state = File::get($this->root.'/state.json');
        $installer = new CandidateInstaller($this->base);
        $installer->install('holy-sheet', self::A);
        $snapshot = $installer->state()['holy-sheet']['restore']['path'].'/baseline/vendor/particle-academy/holy-sheet';
        foreach ($links as $name => $target) {
            $this->assertTrue(is_link($snapshot.'/'.$name), 'A regular file copy would weaken the snapshot.');
            $this->assertSame($target, $this->fileLinkTarget($snapshot.'/'.$name));
        }
        $commands = $this->commands;
        $installer->restore('holy-sheet');
        $this->assertSame($baseline, $this->dependencyState());
        $this->assertSame($state, File::get($this->root.'/state.json'));
        $this->assertSame($commands, $this->commands, 'Exact restore must not resolve Composer again.');
        foreach ($links as $name => $target) {
            $this->assertTrue(is_link($package.'/'.$name));
            $this->assertSame($target, $this->fileLinkTarget($package.'/'.$name));
        }
    }

    public function test_an_escaping_file_link_refuses_before_candidate_mutation(): void
    {
        File::put($this->root.'/foreign.md', 'Foreign bytes must survive');
        $this->fileLink('..'.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'foreign.md', $this->base.'/vendor/CLAUDE.md');
        $state = File::get($this->root.'/state.json');
        try {
            (new CandidateInstaller($this->base))->install('holy-sheet', self::A);
            $this->fail('An external file link cannot be captured as owned dependency bytes.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('unsafe link', $error->getMessage());
        }
        $this->assertSame([], $this->commands);
        $this->assertSame($state, File::get($this->root.'/state.json'));
        $this->assertSame('Foreign bytes must survive', File::get($this->root.'/foreign.md'));
    }

    public function test_changed_snapshot_link_target_refuses_without_restoring(): void
    {
        $package = $this->base.'/vendor/particle-academy/holy-sheet';
        File::put($package.'/AGENTS.md', 'Original instructions');
        File::put($package.'/other.md', 'Different instructions');
        $this->fileLink('AGENTS.md', $package.'/CLAUDE.md');
        $installer = new CandidateInstaller($this->base);
        $installer->install('holy-sheet', self::A);
        $link = $installer->state()['holy-sheet']['restore']['path'].'/baseline/vendor/particle-academy/holy-sheet/CLAUDE.md';
        $this->assertTrue(unlink($link));
        $this->fileLink('other.md', $link);
        $this->refusesUnchanged($installer, 'snapshot');
        $this->assertSame('AGENTS.md', $this->fileLinkTarget($package.'/CLAUDE.md'));
    }

    public function test_an_unavailable_windows_link_helper_refuses_without_candidate_mutation(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Only Windows uses the Node raw-link reader; Unix uses native readlink.');
        }
        $package = $this->base.'/vendor/particle-academy/holy-sheet';
        File::put($package.'/AGENTS.md', 'Original instructions');
        $this->fileLink('AGENTS.md', $package.'/CLAUDE.md');
        $baseline = $this->dependencyState();
        $state = File::get($this->root.'/state.json');
        config(['lab.lanes.node' => $this->root.'/missing-node.exe']);
        try {
            (new CandidateInstaller($this->base))->install('holy-sheet', self::A);
            $this->fail('A failed link helper cannot be treated as a preserved snapshot.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('exact Composer file link', $error->getMessage());
        }
        $this->assertSame([], $this->commands);
        $this->assertSame($state, File::get($this->root.'/state.json'));
        $this->assertSame($baseline, $this->dependencyState());
        $this->assertFileDoesNotExist($this->base.'/storage/app/composer-candidate-history/pending.json');
    }

    public function test_restore_labels_name_a_snapshot_or_the_previous_candidate_instead_of_a_range(): void
    {
        $installer = new CandidateInstaller($this->base);
        $installer->install('holy-sheet', self::A);
        $this->assertSame('(exact prior dependency snapshot)', FixtureCandidateHistory::restoreLabel($installer->state()['holy-sheet']));
        $installer->install('holy-sheet', self::B);
        $this->assertSame(self::A, FixtureCandidateHistory::restoreLabel($installer->state()['holy-sheet']));
    }

    public function test_current_dependency_drift_refuses_without_changing_state_or_files(): void
    {
        $installer = new CandidateInstaller($this->base);
        $installer->install('holy-sheet', self::A);
        File::put($this->base.'/vendor/composer/autoload_classmap.php', 'another owner changed this');
        $this->refusesUnchanged($installer, 'current Composer');
    }

    public function test_interleaved_composer_packages_restore_in_reverse_order_without_overwriting_a_newer_candidate(): void
    {
        $this->installed(self::RELEASE, '^1.0', '1.0.0', 'particle-academy/dark-slide');
        $baseline = $this->dependencyState();
        $installer = new CandidateInstaller($this->base);
        $installer->install('holy-sheet', self::A);
        $stateA = File::get($this->root.'/state.json');
        $bytesA = $this->dependencyState();
        $installer->install('dark-slide', self::B);
        $this->refusesUnchanged($installer, 'current Composer');
        $installer->restore('dark-slide');
        $this->assertSame($stateA, File::get($this->root.'/state.json'));
        $this->assertSame($bytesA, $this->dependencyState());
        $installer->restore('holy-sheet');
        $this->assertSame($baseline, $this->dependencyState());
    }

    public function test_a_snapshot_pointer_outside_the_owned_history_refuses_without_reading_or_moving_it(): void
    {
        $installer = new CandidateInstaller($this->base);
        $installer->install('holy-sheet', self::A);
        $state = $installer->state();
        $state['holy-sheet']['restore']['path'] = $this->root.'/foreign-snapshot';
        File::put($this->root.'/state.json', json_encode($state));
        $this->refusesUnchanged($installer, 'snapshot directory');
    }

    public function test_a_vendor_directory_junction_is_refused_before_any_package_manager_operation(): void
    {
        File::ensureDirectoryExists($this->root.'/foreign');
        File::put($this->root.'/foreign/keep.txt', 'foreign bytes must survive');
        $p = new \Symfony\Component\Process\Process([(string) config('lab.lanes.node'), '-e', 'require("node:fs").symlinkSync(process.argv[1],process.argv[2],"junction")', $this->root.'/foreign', $this->base.'/vendor/scratch-link']);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $state = File::get($this->root.'/state.json');
        try {
            (new CandidateInstaller($this->base))->install('holy-sheet', self::A);
            $this->fail('A directory junction cannot be snapshotted as owned vendor bytes.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('link', $e->getMessage());
        }
        $this->assertSame([], $this->commands);
        $this->assertSame($state, File::get($this->root.'/state.json'));
        $this->assertSame('foreign bytes must survive', File::get($this->root.'/foreign/keep.txt'));
    }

    public function test_a_corrupt_preserved_snapshot_refuses_before_touching_current_files(): void
    {
        $installer = new CandidateInstaller($this->base);
        $installer->install('holy-sheet', self::A);
        $restore = $installer->state()['holy-sheet']['restore'] ?? [];
        $this->assertSame('composer-snapshot', $restore['kind'] ?? null);
        File::put($restore['path'].'/baseline/vendor/composer/installed.php', 'corrupted snapshot');
        $this->refusesUnchanged($installer, 'snapshot');
    }

    public function test_a_failed_install_rolls_back_the_exact_original_bytes_and_state(): void
    {
        $installer = new CandidateInstaller($this->base);
        $bytes = $this->dependencyState();
        $state = File::get($this->root.'/state.json');
        $this->failInstall = true;
        try {
            $installer->install('holy-sheet', self::A);
            $this->fail('The package manager deliberately failed.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('deliberate Composer failure', $e->getMessage());
        }
        $this->assertSame($bytes, $this->dependencyState());
        $this->assertSame($state, File::get($this->root.'/state.json'));
    }

    public function test_wrong_commit_readback_does_not_leave_a_false_candidate_or_changed_vendor(): void
    {
        $installer = new CandidateInstaller($this->base);
        $bytes = $this->dependencyState();
        $state = File::get($this->root.'/state.json');
        $this->wrongReference = true;
        try {
            $installer->install('holy-sheet', self::A);
            $this->fail('A different source commit cannot be installed as A.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('but the lab now holds', $e->getMessage());
        }
        $this->assertSame($bytes, $this->dependencyState());
        $this->assertSame($state, File::get($this->root.'/state.json'));
    }

    public function test_a_selection_write_failure_restores_dependencies_without_rewriting_unchanged_selection(): void
    {
        $baseline = $this->dependencyState();
        $state = File::get($this->root.'/state.json');
        $filesystem = File::getFacadeRoot();
        $selection = $this->root.'/state.json';
        $writes = 0;
        File::partialMock()->shouldReceive('replace')->andReturnUsing(static function ($path, $content, $mode = null) use ($filesystem, $selection, &$writes) {
            if ($path === $selection) {
                $writes++;
                throw new RuntimeException('deliberate selection write failure');
            }

            return $filesystem->replace($path, $content, $mode);
        });
        try {
            (new CandidateInstaller($this->base))->install('holy-sheet', self::A);
            $this->fail('The selection write was deliberately refused.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('deliberate selection write failure', $error->getMessage());
        }
        $this->assertSame($baseline, $this->dependencyState());
        $this->assertSame($state, File::get($selection));
        $this->assertSame(1, $writes, 'Recovery must not try to replace the original state that was never changed.');
        $this->assertFileDoesNotExist($this->base.'/storage/app/composer-candidate-history/pending.json');
    }

    public function test_legacy_range_only_history_refuses_instead_of_claiming_an_exact_restore(): void
    {
        $installer = new CandidateInstaller($this->base);
        File::put($this->root.'/state.json', json_encode(['holy-sheet' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/holy-sheet', 'commit' => self::A, 'original' => '^1.0']]));
        $this->refusesUnchanged($installer, 'exact Composer restore history');
    }

    public function test_originally_absent_selection_is_restored_as_absent_without_a_resolve(): void
    {
        unlink($this->root.'/state.json');
        $baseline = $this->dependencyState();
        $installer = new CandidateInstaller($this->base);
        $installer->install('holy-sheet', self::A);
        $commands = $this->commands;
        $installer->restore('holy-sheet');
        $this->assertFileDoesNotExist($this->root.'/state.json');
        $this->assertSame($baseline, $this->dependencyState());
        $this->assertSame($commands, $this->commands);
    }

    public function test_a_component_swap_failure_recovers_the_exact_installed_candidate_and_preserves_the_blocker(): void
    {
        $installer = new CandidateInstaller($this->base);
        $installer->install('holy-sheet', self::A);
        $candidate = $this->dependencyState();
        $state = File::get($this->root.'/state.json');
        $commands = $this->commands;
        $filesystem = File::getFacadeRoot();
        $blocker = null;
        File::partialMock()->shouldReceive('ensureDirectoryExists')->andReturnUsing(static function ($path, $mode = 0755, $recursive = true) use ($filesystem, &$blocker) {
            $filesystem->ensureDirectoryExists($path, $mode, $recursive);
            if (str_ends_with(str_replace('\\', '/', $path), '/staged')) {
                $blocker = dirname($path).'/outgoing/vendor/KEEP';
                $filesystem->ensureDirectoryExists(dirname($blocker));
                $filesystem->put($blocker, 'Do not overwrite this unexpected destination.');
            }
        });
        try {
            $installer->restore('holy-sheet');
            $this->fail('The outgoing vendor destination was deliberately occupied.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('outgoing dependency and state bytes were recovered', $error->getMessage());
        }
        $this->assertSame($candidate, $this->dependencyState());
        $this->assertSame($state, File::get($this->root.'/state.json'));
        $this->assertSame($commands, $this->commands);
        $this->assertNotNull($blocker);
        $this->assertSame('Do not overwrite this unexpected destination.', File::get($blocker));
        $this->assertFileDoesNotExist($this->base.'/storage/app/composer-candidate-history/pending.json');
    }

    public function test_cache_assets_and_empty_directories_return_to_their_exact_prior_presence_and_bytes(): void
    {
        File::ensureDirectoryExists($this->base.'/bootstrap/cache/empty');
        File::put($this->base.'/bootstrap/cache/packages.php', 'original discovery bytes');
        $baseline = $this->dependencyState();
        Process::fake(function (PendingProcess $process) {
            $constraint = (string) end($process->command);
            preg_match('/#([0-9a-f]{40})/', $constraint, $match);
            $this->installed($match[1], 'dev-main', 'dev-main');
            File::put($this->base.'/bootstrap/cache/packages.php', 'regenerated discovery bytes');
            File::ensureDirectoryExists($this->base.'/public/vendor');
            File::put($this->base.'/public/vendor/package.js', 'published candidate asset');

            return Process::result('');
        });
        $installer = new CandidateInstaller($this->base);
        $installer->install('holy-sheet', self::A);
        $installer->restore('holy-sheet');
        $this->assertSame($baseline, $this->dependencyState());
        $this->assertSame('original discovery bytes', File::get($this->base.'/bootstrap/cache/packages.php'));
        $this->assertDirectoryExists($this->base.'/bootstrap/cache/empty');
        $this->assertDirectoryDoesNotExist($this->base.'/public/vendor');
    }

    private function fileLink(string $target, string $path): void
    {
        // Native Node can create a Windows file link without elevation in
        // Developer Mode; PHP's symlink() may still return Permission denied.
        $process = new \Symfony\Component\Process\Process([(string) config('lab.lanes.node'), '-e',
            'require("node:fs").symlinkSync(process.argv[1],process.argv[2],"file")', $target, $path]);
        $process->setTimeout(10)->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        clearstatcache();
        $this->assertTrue(is_link($path));
        $this->assertSame($target, $this->fileLinkTarget($path));
    }

    private function fileLinkTarget(string $path): string
    {
        $process = new \Symfony\Component\Process\Process([(string) config('lab.lanes.node'), '-e',
            'process.stdout.write(JSON.stringify(require("node:fs").readlinkSync(process.argv[1])))', $path]);
        $process->setTimeout(10)->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function refusesUnchanged(CandidateInstaller $installer, string $reason): void
    {
        $state = File::get($this->root.'/state.json');
        $bytes = $this->dependencyState();
        $commands = $this->commands;
        try {
            $installer->restore('holy-sheet');
            $this->fail('Unverified restoration must refuse.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
        }
        $this->assertSame($state, File::get($this->root.'/state.json'));
        $this->assertSame($bytes, $this->dependencyState());
        $this->assertSame($commands, $this->commands);
    }

    private function installed(string $reference, string $constraint, string $version, string $name = 'particle-academy/holy-sheet'): void
    {
        $repo = substr($name, strlen('particle-academy/'));
        $package = ['name' => $name, 'version' => $version, 'source' => ['type' => 'git', 'url' => 'https://github.com/Particle-Academy/'.$repo.'.git', 'reference' => $reference]];
        $manifest = is_file($this->base.'/composer.json') ? json_decode(File::get($this->base.'/composer.json'), true) : ['require' => []];
        $manifest['require'][$name] = $constraint;
        $packages = is_file($this->base.'/vendor/composer/installed.json') ? json_decode(File::get($this->base.'/vendor/composer/installed.json'), true)['packages'] : [];
        $packages = array_values(array_filter($packages, static fn (array $p): bool => $p['name'] !== $name));
        $packages[] = $package;
        File::put($this->base.'/composer.json', json_encode($manifest));
        File::put($this->base.'/composer.lock', json_encode(['packages' => $packages]));
        File::put($this->base.'/vendor/composer/installed.json', json_encode(['packages' => $packages]));
        File::put($this->base.'/vendor/composer/installed.php', 'generated installed metadata '.++$this->generation);
        File::put($this->base.'/vendor/composer/autoload_classmap.php', 'generated classmap '.$this->generation);
        File::put($this->base.'/vendor/autoload.php', 'generated autoload entry '.$this->generation);
        File::ensureDirectoryExists($this->base.'/vendor/'.$name.'/src');
        File::put($this->base.'/vendor/'.$name.'/src/Identity.php', 'package bytes at '.$reference);
    }

    private function dependencyState(): array
    {
        $files = ['composer.json' => hash_file('sha256', $this->base.'/composer.json'), 'composer.lock' => hash_file('sha256', $this->base.'/composer.lock')];
        foreach (File::allFiles($this->base.'/vendor', true) as $file) {
            $files['vendor/'.str_replace('\\', '/', $file->getRelativePathname())] = hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }
}
