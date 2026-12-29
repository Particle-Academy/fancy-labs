<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\Support\ScopedGitFixture;
use Tests\TestCase;

final class SharedNpmRestoreTest extends TestCase
{
    private string $root;

    private array $commands = [];

    private array $sources = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/shared-npm-restore-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root.'/lab/node_modules/untouched');
        File::put($this->root.'/lab/package.json', '{"private":true}');
        File::put($this->root.'/lab/package-lock.json', '{"baseline":true}');
        File::put($this->root.'/lab/node_modules/untouched/keep.js', 'exact shared bytes');
        config(['lab.certify.candidates' => $this->root.'/state.json', 'lab.shared_npm.root' => $this->root.'/cores']);
        File::put($this->root.'/state.json', json_encode(['unrelated' => ['keep' => true]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public static function cores(): array
    {
        return SharedNpmCandidateTest::cores();
    }

    #[DataProvider('cores')]
    public function test_plain_install_keeps_shared_files_and_restores_each_exact_selection_without_npm(string $repo): void
    {
        $installer = $this->installer($repo);
        $before = $this->files($this->root.'/lab');
        $state = File::get($this->root.'/state.json');
        $installer->install($repo, str_repeat('a', 40));
        $first = $installer->state()[$repo];
        $firstState = File::get($this->root.'/state.json');
        $firstBytes = File::get($first['tarball']);
        $this->assertSame('fixture-tarball', $first['kind']);
        $installer->install($repo, str_repeat('b', 40));
        $second = $installer->state()[$repo];
        $this->assertNotSame($first['tarball'], $second['tarball']);
        $this->assertNotSame($firstBytes, File::get($second['tarball']));
        $calls = $this->commands;
        $installer->restore($repo);
        $this->assertSame($firstState, File::get($this->root.'/state.json'));
        $this->assertSame($first, $installer->state()[$repo]);
        $this->assertSame($firstBytes, File::get($first['tarball']));
        $this->assertFileExists($second['tarball']);
        $installer->restore($repo);
        $this->assertSame($state, File::get($this->root.'/state.json'));
        $this->assertSame($before, $this->files($this->root.'/lab'));
        $this->assertSame($calls, $this->commands, 'No package manager is invoked during restore.');
    }

    public function test_a_tampered_predecessor_refuses_restore_without_changing_state(): void
    {
        $installer = $this->installer('fancy-file-commons');
        $installer->install('fancy-file-commons', str_repeat('a', 40));
        $first = $installer->state()['fancy-file-commons'];
        $installer->install('fancy-file-commons', str_repeat('b', 40));
        $state = File::get($this->root.'/state.json');
        File::append($first['tarball'], 'tampered');
        try {
            $installer->restore('fancy-file-commons');
            $this->fail('A tampered predecessor must refuse.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Cannot verify', $error->getMessage());
        }
        $this->assertSame($state, File::get($this->root.'/state.json'));
    }

    private function installer(string $repo): CandidateInstaller
    {
        Process::fake(function (PendingProcess $process) use ($repo) {
            $command = array_values((array) $process->command);
            $this->commands[] = $command;
            if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
                return $metadata;
            }
            $cwd = str_replace('\\', '/', (string) $process->path);
            if (in_array('--version', $command, true)) {
                return Process::result('12.2.3');
            }
            if (in_array('fetch', $command, true)) {
                File::put($cwd.'/package.json', json_encode(['name' => '@particle-academy/'.$repo, 'version' => '0.5.1']));

                return Process::result('');
            }
            if (in_array('checkout', $command, true)) {
                $this->sources[$cwd] = end($command);

                return Process::result('');
            }
            if (in_array('rev-parse', $command, true)) {
                return Process::result($this->sources[$cwd]);
            }
            if (in_array('install', $command, true) || in_array('build', $command, true)) {
                $this->assertContains('--ignore-scripts', $command);
                $this->assertArrayHasKey($cwd, $this->sources, 'Only the private source is built; shared npm install is forbidden.');

                return Process::result('');
            }
            if (in_array('pack', $command, true)) {
                $this->assertContains('--ignore-scripts', $command);
                $this->assertContains('--workspaces=false', $command);
                $destination = $command[array_search('--pack-destination', $command, true) + 1];
                $pack = NpmPackFixture::make($destination.'/core.tgz', '@particle-academy/'.$repo, '0.5.1',
                    ['index.js' => 'export const sha="'.$this->sources[$cwd].'";'], ['main' => 'index.js']);

                return Process::result(json_encode([$pack['name'] => $pack]));
            }
            throw new RuntimeException('Unexpected fixture command: '.implode(' ', $command));
        });

        return new CandidateInstaller($this->root.'/lab');
    }

    private function files(string $root): array
    {
        $out = [];
        foreach (File::allFiles($root, true) as $file) {
            $out[$file->getRelativePathname()] = hash_file('sha256', $file->getPathname());
        }
        ksort($out);

        return $out;
    }
}
