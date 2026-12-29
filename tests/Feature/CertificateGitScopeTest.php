<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CertificateGit;
use App\Lab\Certify\CertificatePublisher;
use App\Lab\Certify\SourceGit;
use App\Lab\ScriptFreeNpmPack;
use Illuminate\Contracts\Process\ProcessResult as ResultContract;
use Illuminate\Process\PendingProcess;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Symfony\Component\Process\Process as NativeProcess;
use Tests\TestCase;

/** Every destructive old-code call is confined inside a disposable parent repo. */
final class CertificateGitScopeTest extends TestCase
{
    private string $root;

    private string $parent;

    private string $clone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/certificate-git-scope-'.bin2hex(random_bytes(6)));
        $this->parent = $this->root.'/parent';
        $this->clone = $this->parent.'/private-clone';
        File::ensureDirectoryExists($this->parent);
        $this->pinned($this->parent, ['init', '--quiet', '-b', 'main']);
        File::put($this->parent.'/preserved.txt', "base sentinel\n");
        $this->pinned($this->parent, ['add', '--', 'preserved.txt']);
        $this->pinned($this->parent, ['commit', '--quiet', '-m', 'base sentinel']);
        $base = trim($this->pinned($this->parent, ['rev-parse', 'HEAD']));
        $this->pinned($this->parent, ['update-ref', 'refs/remotes/origin/main', $base]);
        File::put($this->parent.'/preserved.txt', "feature sentinel\n");
        $this->pinned($this->parent, ['commit', '--quiet', '-am', 'feature sentinel']);
        File::put($this->parent.'/preserved.txt', "unowned dirty sentinel must survive\n");
        File::ensureDirectoryExists($this->clone);
        $this->pinned($this->clone, ['init', '--quiet', '-b', 'main']);
    }

    protected function tearDown(): void
    {
        if ($this->status()->isFailure() || $this->status()->isError()) {
            fwrite(STDERR, 'Retained private Git scope fixture: '.$this->root.PHP_EOL);
            parent::tearDown();

            return;
        }
        // Only our synthetic root, after every synchronous fixture Git returned.
        $resolved = realpath($this->root);
        $testing = realpath(storage_path('framework/testing'));
        if ($resolved !== false && $testing !== false
            && str_starts_with(str_replace('\\', '/', $resolved), str_replace('\\', '/', $testing).'/certificate-git-scope-')) {
            File::deleteDirectory($this->root);
        }
        parent::tearDown();
    }

    public function test_cleanup_reset_cannot_discover_an_ancestor_when_clone_metadata_disappears(): void
    {
        $before = $this->sentinel();
        $injected = false;
        Process::fake(function (PendingProcess $pending) use (&$injected): ResultContract {
            $operation = $this->operation($pending->command);
            if ($operation === 'fetch') {
                $metadata = realpath($this->clone.'/.git');
                $this->assertNotFalse($metadata);
                $this->assertStringStartsWith(str_replace('\\', '/', realpath($this->root)).'/', str_replace('\\', '/', $metadata));
                File::deleteDirectory($this->clone.'/.git');
                $injected = true;
                throw new RuntimeException('Injected metadata disappearance during fetch.');
            }
            $this->assertSame('reset', $operation, 'Only the cleanup reset may follow the injected failure.');
            $this->assertSame($this->clone, $pending->path);
            $native = new NativeProcess($pending->command, $pending->path, array_replace(
                $this->fixtureEnvironment(), $pending->environment,
            ), timeout: 15);
            $native->run();

            return new ProcessResult($native);
        });
        $failure = null;
        try {
            (new CertificatePublisher($this->clone, $this->root.'/unused-private-remote.git'))
                ->publish(['package' => 'fixture', 'version' => '1.0.0', 'commit' => str_repeat('a', 40)], "{}\n");
        } catch (RuntimeException $exception) {
            $failure = $exception;
        }
        $this->assertTrue($injected);
        $this->assertInstanceOf(RuntimeException::class, $failure);
        $this->assertSame($before, $this->sentinel(), 'A disappearing nested .git must never reset the parent HEAD or its dirty bytes.');
    }

    public function test_each_clone_operation_pins_absolute_metadata_worktree_and_discovery_ceiling(): void
    {
        $seen = [];
        Process::fake(function (PendingProcess $pending) use (&$seen): ResultContract {
            $seen[] = $this->operation($pending->command);
            $this->assertSame(str_replace('\\', '/', $this->clone.'/.git'), str_replace('\\', '/', (string) $this->option($pending->command, '--git-dir')));
            $this->assertSame(str_replace('\\', '/', $this->clone), str_replace('\\', '/', (string) $this->option($pending->command, '--work-tree')));
            $this->assertSame(str_replace('\\', '/', dirname($this->clone)), str_replace('\\', '/', (string) ($pending->environment['GIT_CEILING_DIRECTORIES'] ?? '')));

            return Process::result();
        });
        (new CertificatePublisher($this->clone, $this->root.'/unused-private-remote.git'))->refresh();
        $this->assertSame(['fetch', 'checkout', 'reset'], $seen);
    }

    public function test_a_new_private_clone_still_works_with_explicit_metadata_arguments(): void
    {
        $before = $this->sentinel();
        $destination = $this->root.'/new-publisher-clone';
        $this->assertSame($destination, (new CertificatePublisher($destination, $this->parent))->refresh());
        $this->assertFileExists($destination.'/.git/HEAD');
        $this->assertSame($before, $this->sentinel());
    }

    public function test_a_command_already_built_cannot_fall_back_after_metadata_is_removed(): void
    {
        $before = $this->sentinel();
        $repository = new CertificateGit($this->clone);
        $command = $repository->command(['reset', '--hard', 'origin/main']);
        File::deleteDirectory($this->clone.'/.git');
        $process = new NativeProcess($command, $this->clone, $repository->environment(), timeout: 15);
        $process->run();
        $this->assertFalse($process->isSuccessful(), 'Missing explicit metadata must fail, never discover a parent.');
        $this->assertSame($before, $this->sentinel());
    }

    public function test_inherited_git_context_cannot_redirect_an_operation(): void
    {
        $before = $this->sentinel();
        $repository = new CertificateGit($this->clone);
        $process = new NativeProcess($repository->command(['rev-parse', '--show-toplevel']), $this->parent,
            array_replace($this->fixtureEnvironment(), [
                'GIT_DIR' => $this->parent.'/.git', 'GIT_WORK_TREE' => $this->parent,
                'GIT_INDEX_FILE' => $this->parent.'/.git/index',
            ], $repository->environment()), timeout: 15);
        $process->mustRun();
        $this->assertSame(str_replace('\\', '/', $this->clone), str_replace('\\', '/', trim($process->getOutput())));
        $this->assertSame($before, $this->sentinel());
    }

    public function test_private_metadata_cannot_be_a_gitfile_or_common_directory_escape(): void
    {
        $linked = $this->root.'/linked-private-clone';
        File::ensureDirectoryExists($linked);
        File::put($linked.'/.git', 'gitdir: '.$this->parent.'/.git'."\n");
        $this->assertMetadataRefused(new CertificateGit($linked));
        File::put($this->clone.'/.git/commondir', $this->parent.'/.git'."\n");
        $this->assertMetadataRefused(new CertificateGit($this->clone));
    }

    public function test_caller_options_cannot_override_the_pinned_target(): void
    {
        $repository = new CertificateGit($this->clone);
        foreach ([
            ['--git-dir='.$this->parent.'/.git', 'reset', '--hard', 'origin/main'],
            ['-C', $this->parent, 'reset', '--hard', 'origin/main'],
            ['-c', 'core.worktree='.$this->parent, 'reset', '--hard', 'origin/main'],
            ['-c', 'include.path='.$this->parent.'/.git/config', 'reset', '--hard', 'origin/main'],
        ] as $arguments) {
            $failure = null;
            try {
                $repository->command($arguments);
            } catch (RuntimeException $exception) {
                $failure = $exception;
            }
            $this->assertInstanceOf(RuntimeException::class, $failure, 'Caller options must not replace the pinned target.');
            $this->assertStringContainsString('target', $failure->getMessage());
        }
    }

    public function test_candidate_clones_normal_and_bare_pin_each_creation_and_read_operation(): void
    {
        $before = $this->sentinel();
        $commit = $before['head'];
        foreach ([false, true] as $bare) {
            $destination = $this->root.'/candidate-'.($bare ? 'bare.git' : 'tree');
            $target = new CertificateGit($destination, bare: $bare);
            $calls = [];
            $target->cloneFrom($this->parent, function (array $command, string $cwd, array $environment) use ($target, &$calls, $bare): string {
                $calls[] = $command;
                $this->assertContains('--git-dir='.$target->root().($bare ? '' : '/.git'), $command);
                $this->assertContains('--work-tree='.$target->root(), $command);
                $this->assertSame(dirname($target->root()), $environment['GIT_CEILING_DIRECTORIES']);
                $process = new NativeProcess($command, $cwd, array_replace($this->fixtureEnvironment(), $environment), timeout: 15);
                $process->mustRun();

                return $process->getOutput();
            });
            $this->assertCount($bare ? 5 : 3, $calls);
            if (! $bare) {
                (new NativeProcess($target->command(['checkout', '--quiet', '--detach', $commit]), $this->parent, $target->environment(), timeout: 15))->mustRun();
            }
            $source = new SourceGit($destination);
            $read = new NativeProcess($source->command(['show', $commit.':preserved.txt']), $this->parent, $source->environment(), timeout: 15);
            $read->mustRun();
            $this->assertSame("feature sentinel\n", $read->getOutput());
            $metadata = $destination.($bare ? '' : '/.git');
            if ($bare) {
                $this->assertStringContainsString('bare = true', file_get_contents($metadata.'/config'));
            }
            File::deleteDirectory($metadata);
            $failure = null;
            try {
                $target->command(['reset', '--hard', 'origin/main']);
            } catch (RuntimeException $exception) {
                $failure = $exception;
            }
            $this->assertInstanceOf(RuntimeException::class, $failure);
            $this->assertSame($before, $this->sentinel());
        }
    }

    public function test_a_source_tree_checkout_writes_a_symlink_as_a_file_holding_its_target(): void
    {
        File::put($this->root.'/target.txt', 'preserved.txt');
        $blob = trim($this->pinned($this->parent, ['hash-object', '-w', '--', $this->root.'/target.txt']));
        $this->pinned($this->parent, ['update-index', '--add', '--cacheinfo', '120000,'.$blob.',LINK.md']);
        $this->pinned($this->parent, ['commit', '--quiet', '-m', 'a symlink']);
        $commit = trim($this->pinned($this->parent, ['rev-parse', 'HEAD']));
        $this->assertStringStartsWith('120000 ', $this->pinned($this->parent, ['ls-tree', $commit, '--', 'LINK.md']));

        $target = new CertificateGit($this->root.'/source-tree');
        $run = fn (array $command, string $cwd, array $environment): string => (new NativeProcess(
            $command, $cwd, array_replace($this->fixtureEnvironment(), $environment), timeout: 15))->mustRun()->getOutput();
        $target->cloneFrom($this->parent, $run);
        $run($target->checkoutWithLinksAsFiles($commit), $target->root(), $target->environment());

        $this->assertFalse(is_link($target->root().'/LINK.md'));
        $this->assertSame('preserved.txt', file_get_contents($target->root().'/LINK.md'), 'the bytes git stores for the link');
        $this->expectException(RuntimeException::class);
        $target->checkoutWithLinksAsFiles('main');
    }

    public function test_candidate_checkouts_and_the_real_npm_pack_keep_git_blob_bytes_despite_global_settings(): void
    {
        File::put($this->parent.'/plain.txt', "first\nsecond\n");
        File::put($this->parent.'/forced.txt', "first\nsecond\n");
        File::put($this->parent.'/explicit.txt', "first\nsecond\n");
        File::put($this->parent.'/.gitattributes', "explicit.txt text\n");
        File::put($this->parent.'/package.json', json_encode(['name' => 'candidate-byte-fixture', 'version' => '1.0.0',
            'files' => ['plain.txt', 'forced.txt', 'explicit.txt']], JSON_THROW_ON_ERROR)."\n");
        $this->pinned($this->parent, ['add', '--', '.gitattributes', 'plain.txt', 'forced.txt', 'explicit.txt', 'package.json']);
        $this->pinned($this->parent, ['commit', '--quiet', '-m', 'committed fixture bytes']);
        $commit = trim($this->pinned($this->parent, ['rev-parse', 'HEAD']));
        File::put($this->root.'/global-attributes', "forced.txt text eol=crlf\n");
        File::put($this->root.'/global-config', "[core]\n autocrlf = true\n eol = crlf\n attributesFile = ".str_replace('\\', '/', $this->root)."/global-attributes\n");
        $run = function (array $command, string $cwd, array $environment): string {
            return (new NativeProcess($command, $cwd, array_replace($this->fixtureEnvironment(),
                ['GIT_CONFIG_GLOBAL' => $this->root.'/global-config'], $environment), timeout: 30))->mustRun()->getOutput();
        };
        foreach (['composer', 'npm'] as $route) {
            $target = new CertificateGit($this->root.'/'.$route.'-bytes');
            $target->cloneFrom($this->parent, $run);
            $command = $route === 'composer' ? $target->checkoutWithLinksAsFiles($commit)
                : $target->command(['checkout', '--quiet', '--detach', $commit]);
            $run($command, $target->root(), $target->environment());
            foreach (['plain.txt', 'forced.txt', 'explicit.txt', 'package.json'] as $file) {
                $blob = $this->pinned($this->parent, ['show', $commit.':'.$file]);
                $this->assertSame($blob, File::get($target->root().'/'.$file), $route.' checkout changed '.$file);
            }
            $this->assertSame('1', $target->environment()['GIT_ATTR_NOSYSTEM'] ?? null);
            if ($route === 'npm') {
                $destination = $this->root.'/packed';
                File::ensureDirectoryExists($destination);
                $packed = ScriptFreeNpmPack::run((string) config('lab.kit_site.npm'), $destination,
                    fn (array $args): string => $run($args, $target->root(), $target->environment()));
                $archive = new \PharData($destination.'/'.$packed[0]['filename']);
                foreach (['plain.txt', 'forced.txt', 'explicit.txt', 'package.json'] as $file) {
                    $this->assertSame($this->pinned($this->parent, ['show', $commit.':'.$file]), $archive['package/'.$file]->getContent(), 'Packed bytes differ: '.$file);
                }
            }
        }
    }

    private function assertMetadataRefused(CertificateGit $repository): void
    {
        $failure = null;
        try {
            $repository->command(['reset', '--hard', 'origin/main']);
        } catch (RuntimeException $exception) {
            $failure = $exception;
        }
        $this->assertInstanceOf(RuntimeException::class, $failure, 'Private clone metadata must not escape its root.');
        $this->assertStringContainsString('metadata', $failure->getMessage());
    }

    private function sentinel(): array
    {
        return ['head' => trim($this->pinned($this->parent, ['rev-parse', 'HEAD'])),
            'bytes' => file_get_contents($this->parent.'/preserved.txt')];
    }

    private function fixtureEnvironment(): array
    {
        return ['GIT_DIR' => false, 'GIT_WORK_TREE' => false, 'GIT_COMMON_DIR' => false, 'GIT_INDEX_FILE' => false,
            'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => $this->root.'/nonexistent-global-config'];
    }

    /** Fixture commands themselves NEVER discover an enclosing repository. */
    private function pinned(string $root, array $arguments): string
    {
        $testing = str_replace('\\', '/', realpath(storage_path('framework/testing')));
        $this->assertStringStartsWith($testing.'/certificate-git-scope-', str_replace('\\', '/', realpath($root)));
        $process = new NativeProcess(['git', '--git-dir='.$root.'/.git', '--work-tree='.$root,
            '-c', 'user.name=private fixture', '-c', 'user.email=private@example.invalid',
            '-c', 'maintenance.auto=false', '-c', 'gc.auto=0', ...$arguments], $root, $this->fixtureEnvironment(), timeout: 15);
        $process->mustRun();

        return $process->getOutput();
    }

    private function operation(array $command): string
    {
        foreach ($command as $argument) {
            if (in_array($argument, ['fetch', 'checkout', 'reset'], true)) {
                return $argument;
            }
        }

        return 'unknown';
    }

    private function option(array $command, string $name): ?string
    {
        foreach ($command as $index => $argument) {
            if ($argument === $name) {
                return $command[$index + 1] ?? null;
            }
            if (str_starts_with($argument, $name.'=')) {
                return substr($argument, strlen($name) + 1);
            }
        }

        return null;
    }
}
