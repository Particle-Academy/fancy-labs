<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Terminal\TerminalFixture;
use Illuminate\Support\Facades\File;
use PharData;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class TerminalFixtureTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/terminal-fixture-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root);
        config(['lab.terminal.root' => $this->root, 'lab.certify.candidates' => $this->root.'/registry.json']);
        $this->select(str_repeat('a', 40));
    }

    protected function tearDown(): void
    {
        $this->assertTrue(str_starts_with(realpath($this->root), realpath(storage_path('framework/testing')).DIRECTORY_SEPARATOR));
        $this->assertFalse(is_link($this->root));
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_the_private_consumer_installs_once_and_keeps_its_exact_resolved_state(): void
    {
        $builder = $this->builder();
        $registry = File::get($this->root.'/registry.json');
        $fixture = $builder->ensure('pty');
        $this->assertSame(1, $builder->installs);
        $this->assertSame($fixture, $builder->ensure('pty'));
        $this->assertSame(1, $builder->installs);
        $manifest = json_decode(File::get($fixture['dir'].'/package.json'), true);
        $this->assertSame('flabs-terminal-consumer', $manifest['name']);
        $this->assertTrue($manifest['private']);
        $this->assertSame(['@particle-academy/fancy-pty'], array_keys($manifest['dependencies']));
        $this->assertStringStartsWith('file:', $manifest['dependencies']['@particle-academy/fancy-pty']);
        $this->assertArrayNotHasKey('scripts', $manifest);
        $this->assertSame($registry, File::get($this->root.'/registry.json'));
    }

    public function test_another_selected_commit_gets_another_fixture_and_restoring_keeps_both(): void
    {
        $builder = $this->builder();
        $before = $builder->ensure('pty');
        $registry = File::get($this->root.'/registry.json');
        $this->select(str_repeat('b', 40));
        $after = $builder->ensure('pty');
        $this->assertNotSame($before['key'], $after['key']);
        $this->assertDirectoryExists($before['dir']);
        File::put($this->root.'/registry.json', $registry);
        $this->assertSame($before, $builder->ensure('pty'));
        $this->assertDirectoryExists($after['dir']);
        $this->assertSame(2, $builder->installs);
    }

    public function test_changed_installed_bytes_refuse_without_rebuilding_or_repairing_the_cache(): void
    {
        $builder = $this->builder();
        $fixture = $builder->ensure('pty');
        $path = $fixture['dir'].'/node_modules/@particle-academy/fancy-pty/dist/index.cjs';
        File::append($path, '// tampered');
        try {
            $builder->ensure('pty');
            $this->fail('Changed retained terminal bytes were reused.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('terminal', strtolower($error->getMessage()));
        }
        $this->assertSame(1, $builder->installs);
        $this->assertStringEndsWith('// tampered', File::get($path));
    }

    public function test_a_failed_install_is_preserved_and_never_retried_implicitly(): void
    {
        $builder = $this->builder();
        $builder->failInstall = true;
        try {
            $builder->ensure('pty');
            $this->fail('A failed install succeeded.');
        } catch (RuntimeException $error) {
            $this->assertSame('planted installer failure', $error->getMessage());
        }
        $builder->failInstall = false;
        try {
            $builder->ensure('pty');
            $this->fail('An incomplete terminal fixture was overwritten.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('unfinished terminal fixture', strtolower($error->getMessage()));
        }
        $this->assertSame(1, $builder->installs);
    }

    private function builder(): TerminalFixture
    {
        return new class extends TerminalFixture
        {
            public int $installs = 0;

            public bool $failInstall = false;

            protected function install(string $directory, array $selected, callable $say): void
            {
                $this->installs++;
                if ($this->failInstall) {
                    throw new RuntimeException('planted installer failure');
                }
                $locks = ['packages' => []];
                foreach ($selected as $entry) {
                    $package = $directory.'/node_modules/'.$entry['name'];
                    foreach ($entry['files'] as $file => $digest) {
                        File::ensureDirectoryExists(dirname($package.'/'.$file));
                        $archive = new PharData($entry['tarball']);
                        File::put($package.'/'.$file, $archive['package/'.$file]->getContent());
                    }
                    $locks['packages']['node_modules/'.$entry['name']] = ['version' => $entry['version'], 'integrity' => $entry['integrity']];
                }
                File::put($directory.'/package-lock.json', json_encode($locks));
                File::put($directory.'/node_modules/.package-lock.json', json_encode($locks));
            }
        };
    }

    private function select(string $commit): void
    {
        $tarball = $this->root.'/'.$commit.'.tgz';
        $pack = NpmPackFixture::make($tarball, '@particle-academy/fancy-pty', '0.5.1',
            ['dist/index.cjs' => 'exports.open = () => "real";'], ['main' => 'dist/index.cjs']);
        $entry = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => $pack['name'],
            'version' => $pack['version'], 'commit' => $commit, 'tarball' => $tarball, 'integrity' => $pack['integrity']];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root))->snapshot($entry);
        File::put($this->root.'/registry.json', json_encode(['fancy-pty' => $entry]));
    }
}
