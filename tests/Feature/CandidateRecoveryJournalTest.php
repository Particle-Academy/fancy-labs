<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\ComposerCandidateHistory;
use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Sidecar\SidecarCandidates;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Deterministic failures in owned fake dependencies; no package or provider fetch. */
final class CandidateRecoveryJournalTest extends TestCase
{
    private string $root;

    private string $base;

    private Filesystem $originalFiles;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalFiles = File::getFacadeRoot();
        $this->root = storage_path('framework/testing/recovery-367-'.bin2hex(random_bytes(6)));
        $this->base = $this->root.'/lab';
        File::ensureDirectoryExists($this->base.'/vendor');
        File::put($this->base.'/composer.json', '{}');
        File::put($this->base.'/composer.lock', '{"packages":[]}');
        File::put($this->base.'/vendor/fixture.py', "VALUE = 1\n");
        File::put($this->root.'/state.json', "{}\n");
        config(['lab.certify.candidates' => $this->root.'/state.json']);
    }

    protected function tearDown(): void
    {
        File::swap($this->originalFiles);
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public function test_a_failed_install_abort_keeps_its_journal_and_blocks_the_next_operation(): void
    {
        $history = new ComposerCandidateHistory($this->base);
        $directory = $history->begin('holy-sheet', 'particle-academy/holy-sheet', str_repeat('a', 40), null, []);
        File::put($this->base.'/vendor/fixture.py', "VALUE = 2\n");
        $files = new class extends Filesystem
        {
            public bool $denyOutgoing = true;

            public function ensureDirectoryExists($path, $mode = 0755, $recursive = true)
            {
                if ($this->denyOutgoing && str_ends_with(str_replace('\\', '/', $path), '/outgoing')) {
                    throw new RuntimeException('Fixture refuses the rollback destination.');
                }
                parent::ensureDirectoryExists($path, $mode, $recursive);
            }
        };
        File::swap($files);
        try {
            $history->abort($directory);
            $this->fail('A denied rollback must fail loudly.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Fixture refuses the rollback destination.', $error->getMessage());
        }
        $pending = $this->base.'/storage/app/composer-candidate-history/pending.json';
        $this->assertSame("VALUE = 2\n", File::get($this->base.'/vendor/fixture.py'));
        $this->assertSame("{}\n", File::get($this->root.'/state.json'));
        $this->assertFileExists($pending, 'A failed abort did not restore the baseline and must not discard its blocking journal.');
        try {
            $history->begin('holy-sheet', 'particle-academy/holy-sheet', str_repeat('b', 40), null, []);
            $this->fail('Pending failed recovery must block another install.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('unfinished Composer transaction', $error->getMessage());
        }
        $files->denyOutgoing = false;
        $history->abort($directory);
        $this->assertFileDoesNotExist($pending);
        $this->assertSame("VALUE = 1\n", File::get($this->base.'/vendor/fixture.py'));
        $this->assertSame("{}\n", File::get($this->root.'/state.json'));
    }

    public function test_exact_copy_restores_the_source_timestamp_and_does_not_rewrite_preserved_bytecode(): void
    {
        $python = (new ExecutableFinder)->find('python');
        if ($python === null) {
            $this->markTestSkipped('A system Python is required for the native timestamp-based bytecode control.');
        }
        $source = $this->base.'/vendor/fixture.py';
        $timestamp = 946684800;
        $this->assertTrue(touch($source, $timestamp));
        $cache = trim($this->python($python, 'import py_compile,sys; print(py_compile.compile(sys.argv[1], doraise=True))', $source));
        $before = File::get($cache);
        $history = new ComposerCandidateHistory($this->base);
        $directory = $history->begin('holy-sheet', 'particle-academy/holy-sheet', str_repeat('a', 40), null, []);
        File::put($source, "VALUE = 2\n");
        $history->abort($directory);
        clearstatcache(true, $source);
        $this->assertSame($timestamp, filemtime($source), 'The restored source timestamp must still match its preserved .pyc header.');
        $this->assertSame("VALUE = 1\n", File::get($source));
        $output = $this->python($python, 'import importlib.util,sys; s=importlib.util.spec_from_file_location("owned_fixture",sys.argv[1]); m=importlib.util.module_from_spec(s); sys.dont_write_bytecode=False; s.loader.exec_module(m); print(m.VALUE)', $source);
        $this->assertSame('1', trim($output));
        $this->assertSame($before, File::get($cache), 'The next import must not regenerate an otherwise byte-exact restored cache.');
    }

    private function python(string $python, string $script, string $source): string
    {
        $process = new Process([$python, '-I', '-S', '-B', '-c', $script, $source], $this->base,
            KitProcessEnv::make(':memory:'), null, (float) config('lab.testing.python_control_timeout', 30));
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return $process->getOutput();
    }

    public function test_isolated_python_seeding_keeps_source_mtime_and_cached_bytes(): void
    {
        $python = (new ExecutableFinder)->find('python');
        if ($python === null) {
            $this->markTestSkipped('Python is required for the seed-copy bytecode control.');
        }
        $source = $this->base.'/vendor/fixture.py';
        $this->assertTrue(touch($source, 946684800));
        $cache = trim($this->python($python, 'import py_compile,sys; print(py_compile.compile(sys.argv[1], doraise=True))', $source));
        $before = File::get($cache);
        (new \ReflectionMethod(SidecarCandidates::class, 'copySite'))->invoke(new SidecarCandidates($this->base), $this->base.'/vendor', $this->base.'/seed');
        $copied = $this->base.'/seed/fixture.py';
        clearstatcache(true, $copied);
        $this->assertSame(946684800, filemtime($copied), 'Seeding must preserve a source timestamp that a copied .pyc header names.');
        $cacheName = $this->base.'/seed/__pycache__/'.basename($cache);
        $this->assertSame($before, File::get($cacheName));
        $this->python($python, 'import importlib.util,sys; s=importlib.util.spec_from_file_location("owned_seed",sys.argv[1]); m=importlib.util.module_from_spec(s); sys.dont_write_bytecode=False; s.loader.exec_module(m); print(m.VALUE)', $copied);
        $this->assertSame($before, File::get($cacheName));
    }

    #[DataProvider('copyPaths')]
    public function test_read_only_files_keep_their_mode_bytes_and_source_timestamp(string $copyPath): void
    {
        $source = $this->base.'/vendor/fixture.py';
        $this->assertTrue(touch($source, 946684800));
        $this->assertTrue(chmod($source, 0444));
        clearstatcache(true, $source);
        $mode = fileperms($source) & 0777;
        $caught = null;
        try {
            if ($copyPath === 'snapshot') {
                $history = new ComposerCandidateHistory($this->base);
                $directory = $history->begin('holy-sheet', 'particle-academy/holy-sheet', str_repeat('a', 40), null, []);
                $history->abort($directory);
                $copied = $source;
            } else {
                (new \ReflectionMethod(SidecarCandidates::class, 'copySite'))->invoke(new SidecarCandidates($this->base), $this->base.'/vendor', $this->base.'/seed');
                $copied = $this->base.'/seed/fixture.py';
            }
        } catch (\Throwable $error) {
            $caught = $error;
        }
        $this->assertNull($caught, $caught?->getMessage() ?? 'Read-only copies must work on this platform.');
        clearstatcache(true, $copied);
        $this->assertSame($mode, fileperms($copied) & 0777);
        $this->assertSame(946684800, filemtime($copied));
        $this->assertSame("VALUE = 1\n", File::get($copied));
    }

    public static function copyPaths(): array
    {
        return [['snapshot'], ['seed']];
    }
}
