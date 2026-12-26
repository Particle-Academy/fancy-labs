<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LaneProcess;
use App\Lab\Lanes\ProcessFlowRuntime;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Real launcher/file-write canary, not first-party execution or certification evidence. */
final class FlowPythonBytecodeGuardTest extends TestCase
{
    private ?string $bytecodeRoot = null;

    private bool $ownsBytecodeRoot = false;

    private string $originalBase = '';

    private array $originalBytecodeEnvironment = [];

    protected function tearDown(): void
    {
        if ($this->originalBase !== '') {
            $this->app->setBasePath($this->originalBase);
        }
        foreach ($this->originalBytecodeEnvironment as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        if ($this->ownsBytecodeRoot && $this->bytecodeRoot !== null && is_dir($this->bytecodeRoot)) {
            $root = realpath($this->bytecodeRoot);
            $parent = realpath(dirname($this->bytecodeRoot));
            $this->assertNotFalse($root);
            $this->assertNotFalse($parent);
            $this->assertSame($parent.DIRECTORY_SEPARATOR.basename($this->bytecodeRoot), $root);
            $this->assertStringStartsWith('pybyte385-', basename($root));
            $this->assertFalse(is_link($root));
            File::deleteDirectory($root);
        }
        parent::tearDown();
    }

    public function test_flow_python_disables_bytecode_writes_even_with_a_cache_prefix_and_the_unguarded_control_writes(): void
    {
        $python = (string) config('lab.lanes.python');
        $probe = new Process([$python, '-I', '-B', '-c', 'import sys; print(int(sys.version_info >= (3, 11)))']);
        $probe->setTimeout((float) config('lab.lanes.timeout', 120));
        try {
            $probe->run();
        } catch (ProcessFailedException|ProcessStartFailedException $error) {
            $this->markTestSkipped('Configured Python is unavailable for the native bytecode canary.');
        }
        if (! $probe->isSuccessful() || trim($probe->getOutput()) !== '1') {
            $this->markTestSkipped('Configured Python >=3.11 is unavailable for the native bytecode canary.');
        }

        $this->originalBase = base_path();
        $this->bytecodeRoot = storage_path('framework/testing/pybyte385-'.bin2hex(random_bytes(4)));
        $this->assertDirectoryDoesNotExist($this->bytecodeRoot);
        $this->assertTrue(@mkdir($this->bytecodeRoot, 0777, true), 'Create the owned canary directory exclusively.');
        $this->ownsBytecodeRoot = true;
        foreach (['PYTHONDONTWRITEBYTECODE', 'PYTHONPYCACHEPREFIX'] as $name) {
            $this->originalBytecodeEnvironment[$name] = getenv($name);
        }
        putenv('PYTHONDONTWRITEBYTECODE');
        // Every deliberately unguarded write, including stdlib caches, stays owned.
        putenv('PYTHONPYCACHEPREFIX='.$this->bytecodeRoot.'/g');
        $venv = $this->bytecodeRoot.'/v';
        $create = new Process([$python, '-I', '-B', '-m', 'venv', '--without-pip', $venv], $this->originalBase);
        $create->setTimeout((float) config('lab.lanes.timeout', 120));
        $create->mustRun();
        config(['lab.lanes.python_venv' => $venv]);
        $lab = $this->bytecodeRoot.'/lab';
        File::ensureDirectoryExists($lab.'/lanes/python');
        File::put($lab.'/lanes/python/cache385.py', 'MARKER = "real private import"'."\n");
        File::put($lab.'/lanes/python/flow_runner.py', <<<'PY'
import json
import sys
import cache385
print(json.dumps({"ok": True, "errors": [], "warnings": [], "paused": False,
    "paused_detail": None, "outputs": {"dont_write": sys.dont_write_bytecode, "marker": cache385.MARKER},
    "unsupported": [], "snapshots": [], "snapshots_omitted": 0}))
PY);
        $this->app->setBasePath($lab);
        $before = $this->ownFileManifest($this->bytecodeRoot);
        $runtime = ProcessFlowRuntime::python();
        $command = (new ReflectionProperty($runtime, 'command'))->getValue($runtime);
        $this->assertFalse(in_array('-I', $command, true) && ! in_array('-B', $command, true),
            'An unguarded isolated command would ignore the owned cache-prefix environment; refuse before executing it.');
        $result = $runtime->run(['version' => 1, 'graph' => ['nodes' => [], 'edges' => []]], []);

        $this->assertTrue($result['ok']);
        $this->assertSame('real private import', $result['outputs']['marker']);
        $this->assertTrue($result['outputs']['dont_write'], 'The actual Flow Python process must disable bytecode.');
        $this->assertSame($before, $this->ownFileManifest($this->bytecodeRoot));
        $this->assertDirectoryDoesNotExist($this->bytecodeRoot.'/g');

        $unguarded = array_values(array_filter($command, static fn (string $arg): bool => $arg !== '-B'));
        array_splice($unguarded, 1, 0, ['-X', 'pycache_prefix='.$this->bytecodeRoot.'/u']);
        putenv('PYTHONPYCACHEPREFIX='.$this->bytecodeRoot.'/u');
        $negative = LaneProcess::json('Owned unguarded bytecode control', [...$unguarded, 'run']);
        $this->assertFalse($negative['outputs']['dont_write']);
        $written = $this->ownFileManifest($this->bytecodeRoot.'/u');
        $this->assertNotEmpty($written, 'The control must demonstrate real cache writes, not an inert interpreter.');
        $this->assertNotEmpty(array_filter(array_keys($written), static fn (string $name): bool => str_ends_with($name, '.pyc')));
        $this->assertSame($before, $this->ownFileManifest($this->bytecodeRoot, '/u/'));
    }

    private function ownFileManifest(string $root, ?string $exclude = null): array
    {
        $files = [];
        if (! is_dir($root)) {
            return $files;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if ($exclude !== null && str_starts_with('/'.$name, $exclude)) {
                continue;
            }
            $files[$name] = hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }
}
