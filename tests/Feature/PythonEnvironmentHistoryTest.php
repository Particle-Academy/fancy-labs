<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\ComposerCandidateHistory;
use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Lanes\ProcessDocRuntime;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class PythonEnvironmentHistoryTest extends TestCase
{
    private string $root;

    private string $base;

    private string $venv;

    private string $trustedPython;

    protected function setUp(): void
    {
        parent::setUp();
        $python = (new ExecutableFinder)->find('python');
        if ($python === null) {
            $this->markTestSkipped('A trusted Python interpreter is required for the owned venv history controls.');
        }
        $this->trustedPython = realpath($python);
        $this->root = storage_path('framework/testing/python-history-367-'.bin2hex(random_bytes(6)));
        $this->base = $this->root.'/lab';
        $this->venv = $this->base.'/lanes/python-venv';
        File::ensureDirectoryExists($this->venv.'/lib');
        File::put($this->venv.'/pyvenv.cfg', 'home = '.dirname($this->trustedPython)."\n");
        File::put($this->venv.'/lib/fixture.py', "VALUE = 1\n");
        File::put($this->root.'/state.json', "{}\n");
        config(['lab.certify.candidates' => $this->root.'/state.json']);
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            (new SafePaths(dirname($this->root)))->delete($this->root);
        }
        parent::tearDown();
    }

    private function history(): ComposerCandidateHistory
    {
        return new ComposerCandidateHistory($this->base, $this->venv, $this->trustedPython);
    }

    public function test_an_explicit_python_profile_captures_and_restores_its_venv_bytes(): void
    {
        $history = $this->history();
        $directory = $history->begin('fancy-flow-py', 'fancy-flow', str_repeat('a', 40), null, []);
        File::put($this->venv.'/lib/fixture.py', "VALUE = 2\n");
        $restore = $history->seal($directory);
        $this->assertSame('python-snapshot', $restore['kind'], 'Python must not accidentally snapshot only Composer components.');
        $entry = ['ecosystem' => 'pypi', 'name' => 'fancy-flow', 'commit' => str_repeat('a', 40), 'restore' => $restore];
        $state = ['fancy-flow-py' => $entry];
        $history->commitInstall($directory, $state);
        $this->assertNull($history->restore('fancy-flow-py', $entry, $state));
        $this->assertSame("VALUE = 1\n", File::get($this->venv.'/lib/fixture.py'));
        $this->assertSame("{}\n", File::get($this->root.'/state.json'));
    }

    public function test_standard_lib64_and_interpreter_links_are_preserved_as_links(): void
    {
        File::ensureDirectoryExists($this->venv.'/bin');
        $links = ['lib64' => ['lib', 'dir'], 'bin/python' => [$this->trustedPython, 'file'], 'bin/python3' => ['python', 'file']];
        foreach ($links as $name => [$target, $type]) {
            $this->link($target, $this->venv.'/'.$name, $type);
        }
        $history = $this->history();
        try {
            $directory = $history->begin('fancy-flow-py', 'fancy-flow', str_repeat('a', 40), null, []);
        } catch (RuntimeException $error) {
            $this->fail('A standard venv link was refused: '.$error->getMessage());
        }
        $snapshot = $directory.'/baseline/lanes/python-venv';
        foreach ($links as $name => [$target]) {
            $this->assertTrue(is_link($snapshot.'/'.$name), $name);
            $this->assertSame($target, $this->linkTarget($snapshot.'/'.$name));
        }
        $this->assertTrue(is_dir($snapshot.'/lib64'));
        $history->abort($directory);
        foreach ($links as $name => [$target]) {
            $this->assertTrue(is_link($this->venv.'/'.$name), $name);
            $this->assertSame($target, $this->linkTarget($this->venv.'/'.$name));
        }
    }

    public function test_an_arbitrary_external_file_link_is_refused_without_reading_or_mutating_it(): void
    {
        File::put($this->root.'/foreign.py', 'Foreign bytes');
        $this->link($this->root.'/foreign.py', $this->venv.'/escaped.py', 'file');
        $this->refusesUnsafe();
        $this->assertSame('Foreign bytes', File::get($this->root.'/foreign.py'));
    }

    public function test_a_nonstandard_directory_alias_is_refused_even_when_its_target_is_internal(): void
    {
        $this->link('lib', $this->venv.'/other', 'dir');
        $this->refusesUnsafe();
    }

    public function test_a_python_named_link_to_a_different_external_file_is_not_a_trusted_interpreter(): void
    {
        File::ensureDirectoryExists($this->venv.'/bin');
        File::put($this->root.'/not-python.exe', 'Not the configured interpreter');
        $this->link($this->root.'/not-python.exe', $this->venv.'/bin/python', 'file');
        $this->refusesUnsafe();
    }

    public function test_the_exact_cpython_314_pi_alias_is_preserved_with_the_trusted_interpreter(): void
    {
        File::ensureDirectoryExists($this->venv.'/bin');
        $alias = $this->venv.'/bin/'."\u{1D70B}thon";
        $this->link($this->trustedPython, $alias, 'file');
        $history = $this->history();
        try {
            $directory = $history->begin('fancy-flow-py', 'fancy-flow', str_repeat('a', 40), null, []);
        } catch (RuntimeException $error) {
            $this->fail('The exact CPython 3.14 alias to the pinned interpreter must be preserved: '.$error->getMessage());
        }
        $preserved = $directory.'/baseline/lanes/python-venv/bin/'."\u{1D70B}thon";
        $this->assertTrue(is_link($preserved));
        $this->assertSame($this->trustedPython, $this->linkTarget($preserved));
        $history->abort($directory);
        $this->assertTrue(is_link($alias));
        $this->assertSame($this->trustedPython, $this->linkTarget($alias));
        $this->assertSame(hash_file('sha256', $this->trustedPython), hash_file('sha256', $alias));
    }

    public function test_the_exact_cpython_314_pi_alias_cannot_point_to_a_foreign_file(): void
    {
        File::ensureDirectoryExists($this->venv.'/bin');
        File::put($this->root.'/not-python.exe', 'Not the configured interpreter');
        $this->link($this->root.'/not-python.exe', $this->venv.'/bin/'."\u{1D70B}thon", 'file');
        $this->refusesUnsafe();
        $this->assertSame('Not the configured interpreter', File::get($this->root.'/not-python.exe'));
    }

    public function test_a_different_pi_lookalike_is_not_an_approved_interpreter_alias(): void
    {
        File::ensureDirectoryExists($this->venv.'/bin');
        $this->link($this->trustedPython, $this->venv.'/bin/'."\u{03C0}thon", 'file');
        $this->refusesUnsafe();
    }

    public function test_the_cpython_pi_alias_still_checks_the_pinned_interpreter_bytes(): void
    {
        File::ensureDirectoryExists($this->venv.'/bin');
        $owned = $this->root.'/configured-interpreter';
        File::put($owned, 'Pinned interpreter fixture, never executed');
        $history = new ComposerCandidateHistory($this->base, $this->venv, $owned);
        $this->link($owned, $this->venv.'/bin/'."\u{1D70B}thon", 'file');
        File::put($owned, 'Changed after the trusted identity was pinned');
        $this->refusesUnsafe($history);
        $this->assertSame('Changed after the trusted identity was pinned', File::get($owned));
    }

    public function test_preserved_source_timestamps_are_verified_not_only_copied(): void
    {
        $history = $this->history();
        $directory = $history->begin('fancy-flow-py', 'fancy-flow', str_repeat('a', 40), null, []);
        File::put($this->venv.'/lib/fixture.py', "VALUE = 2\n");
        $preserved = $directory.'/baseline/lanes/python-venv/lib/fixture.py';
        touch($preserved, filemtime($preserved) - 60);
        $caught = null;
        try {
            $history->abort($directory);
        } catch (RuntimeException $error) {
            $caught = $error;
        }
        $this->assertInstanceOf(RuntimeException::class, $caught, 'A changed preserved mtime could invalidate bytecode and must refuse recovery.');
        $this->assertStringContainsString('snapshot', $caught->getMessage());
        $this->assertSame("VALUE = 2\n", File::get($this->venv.'/lib/fixture.py'));
        $this->assertFileExists($this->base.'/storage/app/python-candidate-history/pending.json');
    }

    public function test_a_native_venv_is_usable_after_exact_snapshot_and_abort_on_this_platform(): void
    {
        $create = new Process([$this->trustedPython, '-I', '-B', '-m', 'venv', '--without-pip', $this->venv], $this->base,
            KitProcessEnv::make(':memory:'), null, (float) config('lab.testing.python_source_timeout', 120));
        $create->run();
        $this->assertSame(0, $create->getExitCode(), $create->getErrorOutput());
        $python = ProcessDocRuntime::venvPython($this->venv);
        $history = $this->history();
        $directory = $history->begin('fancy-flow-py', 'fancy-flow', str_repeat('a', 40), null, []);
        File::put($this->venv.'/lib/fixture.py', "VALUE = 2\n");
        $history->abort($directory);
        $process = new Process([$python, '-I', '-B', '-c', 'import sys; print(sys.prefix)'], $this->base,
            KitProcessEnv::make(':memory:'), null, (float) config('lab.testing.python_control_timeout', 30));
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame(realpath($this->venv), realpath(trim($process->getOutput())));
        $this->assertSame("VALUE = 1\n", File::get($this->venv.'/lib/fixture.py'));
    }

    private function refusesUnsafe(?ComposerCandidateHistory $history = null): void
    {
        try {
            ($history ?? $this->history())->begin('fancy-flow-py', 'fancy-flow', str_repeat('a', 40), null, []);
            $this->fail('Unsafe venv links must refuse before creating an installation journal.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('unsafe link', $error->getMessage());
            $this->assertStringContainsString('path=', $error->getMessage(), 'The refused link must be identifiable without opening an environment file.');
        }
        $this->assertSame("{}\n", File::get($this->root.'/state.json'));
        $this->assertFileDoesNotExist($this->base.'/storage/app/python-candidate-history/pending.json');
    }

    private function link(string $target, string $path, string $type): void
    {
        $this->node('require("node:fs").symlinkSync(process.argv[1],process.argv[2],process.argv[3])', [$target, $path, $type]);
    }

    private function linkTarget(string $path): string
    {
        return $this->node('process.stdout.write(require("node:fs").readlinkSync(process.argv[1]))', [$path]);
    }

    private function node(string $script, array $args): string
    {
        $process = new Process([(string) config('lab.lanes.node'), '-e', $script, ...$args], $this->base,
            KitProcessEnv::make(':memory:'), null, (float) config('lab.testing.python_control_timeout', 30));
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return $process->getOutput();
    }
}
