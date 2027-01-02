<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Process as NativeProcess;
use Tests\TestCase;

/** Real Composer, private local VCS and cache; no external repositories, scripts or plugins. */
final class RealComposerExactRestoreTest extends TestCase
{
    private string $root;

    private string $base;

    private array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/composer-vcs-'.bin2hex(random_bytes(5)));
        $this->base = $this->root.'/lab';
        File::ensureDirectoryExists($this->base);
        File::ensureDirectoryExists($this->root.'/repo/src');
        File::ensureDirectoryExists($this->root.'/composer-home');
        config(['lab.certify.candidates' => $this->root.'/state.json']);
        File::put($this->root.'/state.json', "{}\n");
    }

    protected function tearDown(): void
    {
        SafePaths::walk($this->root, static fn (string $file) => @chmod($file, 0777));
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public function test_real_composer_restores_the_locked_release_and_generated_metadata_without_a_new_resolve(): void
    {
        $repo = $this->root.'/repo';
        File::put($repo.'/composer.json', json_encode(['name' => 'particle-academy/holy-sheet', 'description' => 'Private restore fixture', 'type' => 'library', 'autoload' => ['psr-4' => ['RestoreFixture\\' => 'src/']]]));
        File::put($repo.'/src/Identity.php', '<?php namespace RestoreFixture; final class Identity { public const VALUE = "release"; }');
        $this->executeCommand(['git', 'init', '--quiet', '-b', 'main'], $repo);
        $this->commit($repo, 'release');
        $this->executeCommand(['git', 'tag', '1.0.0'], $repo);
        File::put($this->base.'/composer.json', json_encode(['name' => 'lab/private-restore-control', 'repositories' => [['type' => 'vcs', 'url' => $repo], ['packagist.org' => false]], 'require' => ['particle-academy/holy-sheet' => '^1.0'], 'config' => ['allow-plugins' => false]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->executeCommand(['composer', 'install', '--no-interaction', '--no-progress', '--no-plugins', '--no-scripts'], $this->base);
        $baseline = $this->files();

        // This release did not exist when the baseline was locked. A range
        // restore now selects it and regenerates metadata, rather than restoring.
        File::put($repo.'/src/Identity.php', '<?php namespace RestoreFixture; final class Identity { public const VALUE = "candidate-and-newer-release"; }');
        $this->commit($repo, 'candidate');
        $this->executeCommand(['git', 'tag', '1.1.0'], $repo);
        $candidate = trim($this->executeCommand(['git', 'rev-parse', 'HEAD'], $repo));
        Process::fake(function (PendingProcess $process) {
            $cmd = array_values((array) $process->command);
            $this->commands[] = $cmd;
            $p = $this->process($cmd, (string) $process->path);
            $p->run();

            return Process::result($p->getOutput(), $p->getErrorOutput(), $p->getExitCode());
        });

        $installer = new CandidateInstaller($this->base);
        $installer->install('holy-sheet', $candidate);
        $this->assertSame($candidate, $installer->installedReference(['ecosystem' => 'packagist', 'name' => 'particle-academy/holy-sheet']));
        $this->assertNotSame($baseline, $this->files());
        $commands = $this->commands;
        $installer->restore('holy-sheet');

        $this->assertSame($baseline, $this->files(), 'The entire original vendor and Composer manifests must be byte-identical.');
        $this->assertSame($commands, $this->commands, 'No Composer invocation on restore.');
        $this->assertSame("{}\n", File::get($this->root.'/state.json'));
    }

    public function test_real_composer_installs_a_commit_only_the_local_checkout_has_and_restores(): void
    {
        $repo = $this->root.'/repo';
        File::put($repo.'/composer.json', json_encode(['name' => 'particle-academy/holy-sheet', 'description' => 'Private restore fixture', 'type' => 'library', 'autoload' => ['psr-4' => ['RestoreFixture\\' => 'src/']]]));
        File::put($repo.'/src/Identity.php', '<?php namespace RestoreFixture; final class Identity { public const VALUE = "release"; }');
        $this->executeCommand(['git', 'init', '--quiet', '-b', 'main'], $repo);
        $this->commit($repo, 'release');
        $this->executeCommand(['git', 'tag', '1.0.0'], $repo);
        File::put($this->base.'/composer.json', json_encode(['name' => 'lab/private-restore-control', 'repositories' => [['type' => 'vcs', 'url' => $repo, 'canonical' => false], ['packagist.org' => false]], 'require' => ['particle-academy/holy-sheet' => '^1.0'], 'config' => ['allow-plugins' => false]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->executeCommand(['composer', 'install', '--no-interaction', '--no-progress', '--no-plugins', '--no-scripts'], $this->base);
        $baseline = $this->files();

        $local = $this->root.'/checkouts/holy-sheet';
        File::ensureDirectoryExists(dirname($local));
        $this->executeCommand(['git', 'clone', '--quiet', $repo, $local], $this->root);
        $this->executeCommand(['git', 'checkout', '--quiet', '-b', 'fix/private'], $local);
        File::put($local.'/src/Identity.php', '<?php namespace RestoreFixture; final class Identity { public const VALUE = "private"; }');
        $this->commit($local, 'private');
        $candidate = trim($this->executeCommand(['git', 'rev-parse', 'HEAD'], $local));
        // As this estate works: the fix is checked out in a worktree, the checkout is on main.
        $this->executeCommand(['git', 'checkout', '--quiet', 'main'], $local);
        $this->executeCommand(['git', 'worktree', 'add', '--quiet', $this->root.'/worktree', 'fix/private'], $local);
        config(['lab.certify.local_repos' => dirname($local)]);
        Process::fake(function (PendingProcess $process) {
            $p = $this->process(array_values((array) $process->command), (string) $process->path);
            $p->run();

            return Process::result($p->getOutput(), $p->getErrorOutput(), $p->getExitCode());
        });

        $installer = new CandidateInstaller($this->base);
        $installer->install('holy-sheet', $candidate, source: 'local');
        $this->assertSame($candidate, $installer->installedReference(['ecosystem' => 'packagist', 'name' => 'particle-academy/holy-sheet']));
        $this->assertStringContainsString('"private"', File::get($this->base.'/vendor/particle-academy/holy-sheet/src/Identity.php'));
        $this->assertStringContainsString('lab-local-holy-sheet', File::get($this->base.'/composer.json'));
        $this->assertStringStartsWith('local:', $installer->state()['holy-sheet']['source']);

        try {
            $installer->install('holy-sheet', str_repeat('a', 40), source: 'local');
            $this->fail('A commit the checkout does not hold must be refused.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('local candidate copy', $error->getMessage());
        }
        $this->assertSame($candidate, $installer->installedReference(['ecosystem' => 'packagist', 'name' => 'particle-academy/holy-sheet']));

        $installer->restore('holy-sheet');
        $this->assertSame($baseline, $this->files(), 'The local checkout must leave nothing behind in the lab manifests.');
    }

    private function commit(string $repo, string $message): void
    {
        $this->executeCommand(['git', 'add', '--', 'composer.json', 'src/Identity.php'], $repo);
        $this->executeCommand(['git', '-c', 'user.name=Lab restore fixture', '-c', 'user.email=lab@example.invalid', 'commit', '--quiet', '-m', $message], $repo);
    }

    private function process(array $command, string $cwd): NativeProcess
    {
        // Composer's network switch also refuses initial LOCAL git cache
        // clones. There are no external repositories; Git permits file only.
        $env = KitProcessEnv::make($this->root.'/test.sqlite', ['COMPOSER_HOME' => $this->root.'/composer-home', 'COMPOSER_CACHE_DIR' => $this->root.'/composer-cache', 'COMPOSER_DISABLE_NETWORK' => '0', 'COMPOSER_NO_AUDIT' => '1', 'GIT_ALLOW_PROTOCOL' => 'file']);
        $p = new NativeProcess($command, $cwd, $env);
        $p->setTimeout(120);

        return $p;
    }

    private function executeCommand(array $command, string $cwd): string
    {
        $p = $this->process($command, $cwd);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());

        return $p->getOutput();
    }

    private function files(): array
    {
        $files = [];
        foreach (['composer.json', 'composer.lock'] as $name) {
            $files[$name] = hash_file('sha256', $this->base.'/'.$name);
        }
        foreach (File::allFiles($this->base.'/vendor', true) as $file) {
            $files['vendor/'.str_replace('\\', '/', $file->getRelativePathname())] = hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }
}
