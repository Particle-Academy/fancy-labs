<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\ProcessDocRuntime;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Symfony\Component\Process\Process as ChildProcess;
use Tests\Support\PythonSourceFixture;
use Tests\TestCase;

final class HolySheetPythonRestoreTest extends TestCase
{
    private const FIRST = 'cccccccccccccccccccccccccccccccccccccccc';

    private const NEXT = 'dddddddddddddddddddddddddddddddddddddddd';

    private string $root;

    private string $shared;

    private array $commands = [];

    private bool $failPip = false;

    private bool $changeSharedDuringPip = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/holy-sheet-python-'.bin2hex(random_bytes(4)));
        $this->shared = $this->root.'/shared-venv';
        File::ensureDirectoryExists($this->shared.'/Lib/site-packages');
        File::ensureDirectoryExists($this->root.'/lanes/python');
        File::put($this->root.'/lanes/python/requirements.txt', "fancy-holy-sheet==0.9.1\n");
        File::put($this->shared.'/Lib/site-packages/approved_dependency.py', 'approved framework bytes');
        File::put($this->shared.'/Lib/site-packages/baseline.pyc', "original pyc header\0");
        config(['lab.certify.candidates' => $this->root.'/state.json', 'lab.lanes.python_venv' => $this->shared, 'cache.default' => 'array']);
        File::put(config('lab.certify.candidates'), '[]');
        $this->app->instance(CandidateInstaller::class, new CandidateInstaller($this->root));
        $this->fakePip();
    }

    protected function tearDown(): void
    {
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public function test_install_and_restore_preserve_shared_pyc_bytes_without_reinstalling_a_release(): void
    {
        $installer = app(CandidateInstaller::class);
        $shared = $this->files($this->shared);
        $installer->install('holy-sheet-py', self::FIRST);

        $this->assertSame($shared, $this->files($this->shared), 'Installing the candidate must not regenerate shared bytecode.');
        $entry = $installer->state()['holy-sheet-py'];
        $this->assertSame('isolated-python', $entry['kind']);
        $this->assertStringStartsWith(str_replace('\\', '/', $this->shared).'-candidates/', str_replace('\\', '/', $entry['path']));
        $this->assertSame('approved framework bytes', file_get_contents($entry['path'].'/venv/Lib/site-packages/approved_dependency.py'));
        $calls = count($this->commands);
        $installer->restore('holy-sheet-py');

        $this->assertSame($calls, count($this->commands), 'Restoration must not call pip or PyPI.');
        $this->assertSame([], $installer->state());
        $this->assertDirectoryExists($entry['path']);
        $this->assertSame($shared, $this->files($this->shared));
    }

    public function test_swaps_restore_the_exact_preceding_entry_and_environment(): void
    {
        $installer = app(CandidateInstaller::class);
        $installer->install('holy-sheet-py', self::FIRST);
        $first = $installer->state()['holy-sheet-py'];
        $this->assertArrayHasKey('path', $first, 'The candidate needs its own retained environment.');
        $bytes = $this->files($first['path']);
        $installer->install('holy-sheet-py', self::NEXT);
        $this->assertNotSame($first['path'], $installer->state()['holy-sheet-py']['path']);
        $installer->restore('holy-sheet-py');
        $this->assertSame($first, $installer->state()['holy-sheet-py']);
        $this->assertSame($bytes, $this->files($first['path']));
    }

    public function test_failed_pip_preserves_prior_state_and_shared_bytecode(): void
    {
        $before = file_get_contents(config('lab.certify.candidates'));
        $shared = $this->files($this->shared);
        $this->failPip = true;
        try {
            app(CandidateInstaller::class)->install('holy-sheet-py', self::FIRST);
            $this->fail('The deliberately failed installer must refuse.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('pip install', $e->getMessage());
        }
        $this->assertSame($before, file_get_contents(config('lab.certify.candidates')));
        $this->assertSame($shared, $this->files($this->shared));
    }

    public function test_a_changed_predecessor_refuses_without_state_changes_or_pip_calls(): void
    {
        $installer = app(CandidateInstaller::class);
        $installer->install('holy-sheet-py', self::FIRST);
        $first = $installer->state()['holy-sheet-py'];
        $this->assertArrayHasKey('path', $first, 'The candidate needs its own retained environment.');
        $installer->install('holy-sheet-py', self::NEXT);
        File::put($first['path'].'/venv/Lib/site-packages/baseline.pyc', 'changed bytecode');
        $state = file_get_contents(config('lab.certify.candidates'));
        $calls = count($this->commands);
        try {
            $installer->restore('holy-sheet-py');
            $this->fail('Changed predecessor bytes must refuse.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('previous candidate bytes', $e->getMessage());
        }
        $this->assertSame($calls, count($this->commands));
        $this->assertSame($state, file_get_contents(config('lab.certify.candidates')));
    }

    public function test_legacy_shared_history_is_not_silently_reinstalled_or_removed(): void
    {
        $state = json_encode(['holy-sheet-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-holy-sheet', 'commit' => self::FIRST, 'original' => '==0.9.1']]);
        File::put(config('lab.certify.candidates'), $state);
        $this->assertSame('(unknown; restore refused)', FixtureCandidateHistory::restoreLabel(json_decode($state, true)['holy-sheet-py']));
        $caught = null;
        try {
            app(CandidateInstaller::class)->restore('holy-sheet-py');
        } catch (RuntimeException $e) {
            $caught = $e;
        }
        $this->assertInstanceOf(RuntimeException::class, $caught, 'A prior byte snapshot cannot be reconstructed from a version string.');
        $this->assertStringContainsString('restore history', $caught->getMessage());
        $this->assertSame([], $this->commands);
        $this->assertSame($state, file_get_contents(config('lab.certify.candidates')));
    }

    public function test_changed_shared_baseline_refuses_restore_even_without_a_previous_candidate_entry(): void
    {
        $installer = app(CandidateInstaller::class);
        $installer->install('holy-sheet-py', self::FIRST);
        $first = $installer->state()['holy-sheet-py'];
        $installer->install('holy-sheet-py', self::NEXT);
        File::put($this->shared.'/Lib/site-packages/baseline.pyc', 'changed by another operation');
        $installer->restore('holy-sheet-py');
        $this->assertSame($first, $installer->state()['holy-sheet-py'], 'An exact private predecessor is still usable.');
        $state = file_get_contents(config('lab.certify.candidates'));
        $calls = count($this->commands);
        $caught = null;
        try {
            $installer->restore('holy-sheet-py');
        } catch (RuntimeException $e) {
            $caught = $e;
        }
        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertStringContainsString('shared Python baseline', $caught->getMessage());
        $this->assertSame($calls, count($this->commands));
        $this->assertSame($state, file_get_contents(config('lab.certify.candidates')));
        $this->assertSame('changed by another operation', file_get_contents($this->shared.'/Lib/site-packages/baseline.pyc'));
    }

    public function test_changed_shared_baseline_during_install_refuses_to_publish_a_candidate(): void
    {
        $before = file_get_contents(config('lab.certify.candidates'));
        $this->changeSharedDuringPip = true;
        $caught = null;
        try {
            app(CandidateInstaller::class)->install('holy-sheet-py', self::FIRST);
        } catch (RuntimeException $e) {
            $caught = $e;
        }
        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertStringContainsString('shared Python baseline', $caught->getMessage());
        $this->assertSame($before, file_get_contents(config('lab.certify.candidates')));
        $this->assertSame('changed by another operation', file_get_contents($this->shared.'/Lib/site-packages/baseline.pyc'));
    }

    public function test_document_operations_execute_the_selected_venv_without_writing_either_environment(): void
    {
        [$entry, $history] = $this->realEnvironments();
        $shared = $this->files($this->shared);
        $runtime = ProcessDocRuntime::python();
        $this->assertSame(self::FIRST, $runtime->package('workbook')['reference']);
        $this->assertSame('private workbook', $runtime->schema('workbook')['selected']);
        $this->assertSame([], $runtime->validate('workbook', ['sheets' => []]));
        $path = $this->root.'/output.xlsx';
        $this->assertSame([], $runtime->write('workbook', ['sheets' => []], $path));
        $this->assertSame('private workbook', file_get_contents($path));
        $this->assertSame('private workbook', $runtime->read('workbook', $path)['selected']);
        $this->assertSame('shared deck', $runtime->schema('deck')['selected']);
        $this->assertSame('shared document', $runtime->schema('document')['selected']);
        $this->assertSame($entry['artifact'], $history->snapshot($entry), 'Execution must not rewrite private pyc bytes.');
        $this->assertSame($shared, $this->files($this->shared), 'Other kinds must not rewrite shared caches.');
    }

    public function test_registry_fallback_also_preserves_shared_bytecode(): void
    {
        $this->createRealVenv($this->shared, 'shared', null);
        $before = $this->files($this->shared);
        $this->assertSame('shared workbook', ProcessDocRuntime::python()->schema('workbook')['selected']);
        $this->assertSame($before, $this->files($this->shared));
    }

    public function test_a_pth_shadow_outside_the_selected_venv_cannot_receive_writer_credit(): void
    {
        [$entry, $history] = $this->realEnvironments();
        $site = $this->site($entry['path'].'/venv');
        File::ensureDirectoryExists($this->root.'/shadow');
        File::move($site.'/holy_sheet.py', $this->root.'/shadow/holy_sheet.py');
        File::put($site.'/external.pth', $this->root.'/shadow');
        $entry['artifact'] = $history->snapshot($entry);
        File::put(config('lab.certify.candidates'), json_encode(['holy-sheet-py' => $entry]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('outside the selected Python environment');
        ProcessDocRuntime::python()->package('workbook');
    }

    private function realEnvironments(): array
    {
        $this->createRealVenv($this->shared, 'shared', null);
        $root = $this->shared.'-candidates/real-proof';
        $this->createRealVenv($root.'/venv', 'private', self::FIRST);
        $entry = ['kind' => 'isolated-python', 'ecosystem' => 'pypi', 'name' => 'fancy-holy-sheet', 'commit' => self::FIRST, 'version' => '0.13.3', 'path' => $root];
        $history = new FixtureCandidateHistory($this->shared.'-candidates', $this->root);
        $entry['artifact'] = $history->snapshot($entry);
        File::put(config('lab.certify.candidates'), json_encode(['holy-sheet-py' => $entry]));

        return [$entry, $history];
    }

    private function createRealVenv(string $venv, string $label, ?string $commit): void
    {
        $process = new ChildProcess([(string) config('lab.lanes.python'), '-B', '-m', 'venv', '--without-pip', $venv]);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $site = $this->site($venv);
        foreach (['holy_sheet' => ['fancy-holy-sheet', 'workbook'], 'dark_slide' => ['fancy-dark-slide', 'deck'], 'last_word' => ['fancy-last-word', 'document']] as $module => [$name, $kind]) {
            $selected = json_encode($label.' '.$kind);
            File::put($site.'/'.$module.'.py', "from pathlib import Path\ndef tool_definition(): return {'selected': {$selected}}\ndef json_schema(): return tool_definition()\ndef validate(doc): return []\ndef write(doc,path):\n    Path(path).write_text({$selected})\n    return {'bytes': 1}\ndef describe(path): return tool_definition()\ndef read(path): return tool_definition()\n");
            $dist = $site.'/'.str_replace('-', '_', $name).'-0.13.3.dist-info';
            File::ensureDirectoryExists($dist);
            File::put($dist.'/METADATA', "Name: {$name}\nVersion: 0.13.3\n");
            if ($commit !== null && $kind === 'workbook') {
                File::put($dist.'/direct_url.json', json_encode(['vcs_info' => ['commit_id' => $commit]]));
            }
        }
    }

    private function site(string $venv): string
    {
        $child = new ChildProcess([ProcessDocRuntime::venvPython($venv), '-I', '-B', '-c', 'import sysconfig;print(sysconfig.get_path("purelib"))']);
        $child->run();
        $this->assertSame(0, $child->getExitCode(), $child->getErrorOutput());

        return trim($child->getOutput());
    }

    private function files(string $root): array
    {
        $files = [];
        foreach (File::allFiles($root, true) as $file) {
            $files[str_replace('\\', '/', $file->getRelativePathname())] = hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }

    private function fakePip(): void
    {
        $commits = [];
        Process::fake(function (PendingProcess $process) use (&$commits) {
            $command = (array) $process->command;
            $this->commands[] = $command;
            if (($proof = PythonSourceFixture::response($process)) !== null) {
                return $proof;
            }
            if (in_array('venv', $command, true)) {
                $venv = end($command);
                File::ensureDirectoryExists($venv.'/Scripts');
                File::ensureDirectoryExists($venv.'/Lib/site-packages');
                File::put($venv.'/Scripts/python.exe', 'fake interpreter; never executed');
                File::put($venv.'/pyvenv.cfg', 'owned fake venv');
            }
            if (in_array('pip', $command, true)) {
                $venv = str_replace('\\', '/', dirname(dirname($command[0])));
                File::put($venv.'/Lib/site-packages/baseline.pyc', 'regenerated header');
                if ($this->changeSharedDuringPip) {
                    File::put($this->shared.'/Lib/site-packages/baseline.pyc', 'changed by another operation');
                }
                preg_match('/@([a-f0-9]{40})$/', (string) end($command), $match);
                $commits[$command[0]] = $match[1] ?? null;
                if ($this->failPip) {
                    return Process::result('', 'deliberate pip failure', 1);
                }
            }
            if (in_array('-c', $command, true)) {
                return Process::result(json_encode(['commit' => $commits[$command[0]] ?? null, 'version' => '0.13.3']));
            }

            return Process::result('');
        });
    }
}
