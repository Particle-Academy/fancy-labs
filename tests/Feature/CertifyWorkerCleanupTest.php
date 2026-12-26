<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\CertifyWorkerCleanup;
use Tests\TestCase;

final class CertifyWorkerCleanupTest extends TestCase
{
    private string $root;

    private ?Process $worker = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/certify-cleanup-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root.'/decoy');
        File::ensureDirectoryExists($this->root.'/repo');
        $this->git($this->root.'/decoy', ['init', '-q', '-b', 'main']);
        File::put($this->root.'/decoy/sentinel.txt', "committed decoy\n");
        $this->git($this->root.'/decoy', ['add', '--', 'sentinel.txt']);
        $this->git($this->root.'/decoy', ['commit', '-q', '-m', 'decoy']);
        File::put($this->root.'/decoy/sentinel.txt', "dirty decoy must survive\n");
        $this->git($this->root.'/repo', ['init', '-q', '-b', 'main']);
    }

    protected function tearDown(): void
    {
        $this->worker?->stop();
        if ($this->status()->isFailure() || $this->status()->isError()) {
            fwrite(STDERR, 'Retained cleanup fixture: '.$this->root.PHP_EOL);
        } else {
            $real = realpath($this->root);
            $testing = realpath(storage_path('framework/testing'));
            if ($real !== false && $testing !== false
                && str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $testing).'/certify-cleanup-')) {
                File::deleteDirectory($this->root);
            }
        }
        parent::tearDown();
    }

    #[DataProvider('wrapperStates')]
    public function test_reaping_finds_actual_php_and_git_and_keeps_decoy_unchanged(bool $knownWrappers): void
    {
        // Missing implementation fails before starting any child process.
        $this->assertTrue(class_exists(CertifyWorkerCleanup::class));
        $before = ['head' => trim($this->git($this->root.'/decoy', ['rev-parse', 'HEAD'])),
            'bytes' => file_get_contents($this->root.'/decoy/sentinel.txt')];
        $this->worker = new Process([PHP_BINARY, base_path('tests/Support/fixtures/certify-cleanup-worker.php'), $this->root, '5'],
            $this->root.'/decoy', timeout: 10);
        $this->worker->start();
        $until = microtime(true) + 10;
        while (! is_file($this->root.'/ready.json') && $this->worker->isRunning() && microtime(true) < $until) {
            usleep(10000);
        }
        $this->assertFileExists($this->root.'/ready.json', $this->worker->getErrorOutput());
        $ready = json_decode((string) file_get_contents($this->root.'/ready.json'), true, flags: JSON_THROW_ON_ERROR);
        // An empty wrapper list models the original bug: wrappers already
        // looked stopped, while real PHP/Git descendants still existed.
        $report = CertifyWorkerCleanup::stop($this->root, $knownWrappers ? [$this->worker] : []);
        $this->assertTrue($report['safe_to_delete']);
        $this->assertSame([], $report['remaining']);
        $this->assertContains($ready['pid'], array_column($report['seen'], 'pid'));
        $this->assertNotEmpty(array_filter($report['seen'], static fn (array $p): bool => in_array(strtolower($p['name']), ['git', 'git.exe'], true)));
        $this->assertFalse($this->worker->isRunning());
        $this->assertFileDoesNotExist($this->root.'/late-child.txt');
        $this->assertSame($before, ['head' => trim($this->git($this->root.'/decoy', ['rev-parse', 'HEAD'])),
            'bytes' => file_get_contents($this->root.'/decoy/sentinel.txt')]);
    }

    public static function wrapperStates(): array
    {
        return ['wrappers already gone' => [false], 'parent must reap known children' => [true]];
    }

    private function git(string $root, array $arguments): string
    {
        $process = new Process(['git', '--git-dir='.$root.'/.git', '--work-tree='.$root,
            '-c', 'user.name=fixture', '-c', 'user.email=fixture@example.invalid',
            '-c', 'maintenance.auto=false', '-c', 'gc.auto=0', ...$arguments], $root, [
                'GIT_DIR' => false, 'GIT_WORK_TREE' => false, 'GIT_COMMON_DIR' => false,
                'GIT_INDEX_FILE' => false, 'GIT_CEILING_DIRECTORIES' => $this->root,
            ], timeout: 15);
        $process->mustRun();

        return $process->getOutput();
    }
}
