<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\AgentChat\AgentChatGraphCandidate;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\SafePaths;
use App\Lab\Sidecar\SidecarCandidates;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Process as ChildProcess;
use Tests\Support\NpmPackFixture;
use Tests\Support\ScopedGitFixture;
use Tests\TestCase;

final class FixtureCandidateRestoreTest extends TestCase
{
    private const OLD = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const NEXT = 'cccccccccccccccccccccccccccccccccccccccc';

    private string $root;

    private array $previous;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/candidate-restore-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->root.'/sign/candidates/composer/previous/src');
        File::put($this->root.'/sign/candidates/composer/previous/composer.json', '{"name":"particle-academy/fancy-sign"}');
        File::put($this->root.'/sign/candidates/composer/previous/src/Signer.php', "prior candidate\x00\r\nexact bytes\n");
        $this->previous = [
            'ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-sign', 'commit' => self::OLD,
            'original' => '', 'source' => 'github', 'branch' => 'release', 'kind' => 'host-path',
            'path' => $this->root.'/sign/candidates/composer/previous', 'version' => '0.3.0',
            'owner_metadata' => ['retain' => true, 'weight' => 1.0],
        ];
        config(['lab.certify.candidates' => $this->root.'/lab-candidates.json', 'lab.sign.root' => $this->root.'/sign']);
        $this->writeState(['fancy-sign-php' => $this->previous, 'untouched-package' => ['commit' => self::OLD]]);
        $this->app->instance(CandidateInstaller::class, new CandidateInstaller($this->root));
        $this->fakeInstall();
    }

    protected function tearDown(): void
    {
        if ($this->status()->isFailure() || $this->status()->isError()) {
            fwrite(STDERR, 'Retained native candidate fixture: '.$this->root.PHP_EOL);
        } else {
            (new SafePaths(dirname($this->root)))->delete($this->root);
        }
        parent::tearDown();
    }

    public function test_replacing_a_fixture_candidate_keeps_its_previous_bytes_and_restores_its_exact_entry(): void
    {
        $bytes = file_get_contents($this->previous['path'].'/src/Signer.php');
        $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', 'commit' => self::NEXT])->assertSuccessful();
        $this->assertFileExists($this->previous['path'].'/src/Signer.php', 'Replacing a candidate must not delete the previous candidate.');
        $this->assertSame($bytes, file_get_contents($this->previous['path'].'/src/Signer.php'));

        $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', '--restore' => true])
            ->expectsOutputToContain(self::OLD)->assertSuccessful();
        $this->assertSame($this->previous, app(CandidateInstaller::class)->state()['fancy-sign-php']);
        $this->assertSame($bytes, file_get_contents($this->previous['path'].'/src/Signer.php'));
        $this->assertSame(['commit' => self::OLD], app(CandidateInstaller::class)->state()['untouched-package']);
    }

    public function test_legacy_restore_without_verified_history_refuses_and_leaves_entry_and_bytes_untouched(): void
    {
        $state = file_get_contents($this->root.'/lab-candidates.json');
        $bytes = file_get_contents($this->previous['path'].'/src/Signer.php');
        $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', '--restore' => true])->assertFailed();
        $this->assertSame($state, file_get_contents($this->root.'/lab-candidates.json'));
        $this->assertFileExists($this->previous['path'].'/src/Signer.php');
        $this->assertSame($bytes, file_get_contents($this->previous['path'].'/src/Signer.php'));
        Process::assertNothingRan();
    }

    public function test_a_failed_replacement_preserves_the_existing_entry_and_candidate_bytes(): void
    {
        $state = file_get_contents($this->root.'/lab-candidates.json');
        $bytes = file_get_contents($this->previous['path'].'/src/Signer.php');
        Process::fake(fn () => Process::result('', 'clone failed', 1));
        $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', 'commit' => self::NEXT])->assertFailed();
        $this->assertSame($state, file_get_contents($this->root.'/lab-candidates.json'));
        $this->assertFileExists($this->previous['path'].'/src/Signer.php');
        $this->assertSame($bytes, file_get_contents($this->previous['path'].'/src/Signer.php'));
    }

    public function test_repeated_swaps_restore_one_exact_predecessor_at_a_time(): void
    {
        $installer = app(CandidateInstaller::class);
        $installer->install('fancy-sign-php', self::NEXT);
        $middle = $installer->state()['fancy-sign-php'];
        $this->fakeInstall(str_repeat('d', 40));
        $installer->install('fancy-sign-php', str_repeat('d', 40));
        $installer->restore('fancy-sign-php');
        $this->assertSame($middle, $installer->state()['fancy-sign-php']);
        $installer->restore('fancy-sign-php');
        $this->assertSame($this->previous, $installer->state()['fancy-sign-php']);
        $this->assertFileExists($middle['path'].'/new-code.php', 'Restoring retains the replaced candidate files too.');
    }

    public function test_same_commit_reinstall_uses_a_distinct_artifact_and_can_restore_the_previous_entry(): void
    {
        $installer = app(CandidateInstaller::class);
        $installer->install('fancy-sign-php', self::NEXT);
        $first = $installer->state()['fancy-sign-php'];
        File::put($first['path'].'/local-proof.bin', "exact existing bytes\x00");
        $installer->install('fancy-sign-php', self::NEXT);
        $second = $installer->state()['fancy-sign-php'];
        $this->assertNotSame($first['path'], $second['path']);
        $installer->restore('fancy-sign-php');
        $this->assertSame($first, $installer->state()['fancy-sign-php']);
        $this->assertSame("exact existing bytes\x00", file_get_contents($first['path'].'/local-proof.bin'));
    }

    public function test_missing_or_changed_previous_bytes_refuse_before_changing_the_current_entry(): void
    {
        $installer = app(CandidateInstaller::class);
        $installer->install('fancy-sign-php', self::NEXT);
        $current = $installer->state()['fancy-sign-php'];
        $state = file_get_contents($this->root.'/lab-candidates.json');
        File::put($this->previous['path'].'/src/Signer.php', 'corrupted');
        $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', '--restore' => true])->assertFailed();
        $this->assertSame($state, file_get_contents($this->root.'/lab-candidates.json'));
        File::delete($this->previous['path'].'/src/Signer.php');
        $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', '--restore' => true])->assertFailed();
        $this->assertSame($state, file_get_contents($this->root.'/lab-candidates.json'));
        $this->assertFileExists($current['path'].'/new-code.php');
    }

    public function test_an_explicitly_empty_baseline_restores_without_deleting_artifact_bytes(): void
    {
        $this->writeState(['untouched-package' => ['commit' => self::OLD]]);
        $installer = app(CandidateInstaller::class);
        $installer->install('fancy-sign-php', self::NEXT);
        $current = $installer->state()['fancy-sign-php'];
        $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', '--restore' => true])
            ->expectsOutputToContain('artifact files retained')->assertSuccessful();
        $this->assertArrayNotHasKey('fancy-sign-php', $installer->state());
        $this->assertFileExists($current['path'].'/new-code.php');
    }

    public function test_corrupt_state_cannot_be_mistaken_for_an_empty_baseline(): void
    {
        foreach (['{broken', 'null', '[{"commit":"x"}]', '{"fancy-sign-php":false}'] as $invalid) {
            File::put($this->root.'/lab-candidates.json', $invalid);
            $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', 'commit' => self::NEXT])->assertFailed();
            $this->assertSame($invalid, file_get_contents($this->root.'/lab-candidates.json'));
            $this->assertFileExists($this->previous['path'].'/src/Signer.php');
        }
        Process::assertNothingRan();
    }

    public function test_an_artifact_outside_its_configured_candidate_root_is_refused(): void
    {
        $previous = $this->previous;
        $previous['path'] = $this->root;
        $this->writeState(['fancy-sign-php' => $previous]);
        $before = file_get_contents($this->root.'/lab-candidates.json');
        $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', 'commit' => self::NEXT])->assertFailed();
        $this->assertSame($before, file_get_contents($this->root.'/lab-candidates.json'));
        Process::assertNothingRan();
    }

    public function test_unverifiable_legacy_npm_and_python_baselines_refuse_before_mutating_anything(): void
    {
        foreach (['fancy-service-token-js' => ['npm', 'tarball', '@particle-academy/fancy-service-token'],
            'fancy-service-token-py' => ['pypi', 'git', 'fancy-service-token'],
            'fancy-fun-lab-py' => ['pypi', 'git', 'fancy-fun-lab']] as $repo => [$ecosystem, $kind, $name]) {
            $this->writeState([$repo => ['ecosystem' => $ecosystem, 'kind' => $kind, 'name' => $name, 'commit' => self::OLD, 'version' => '0.1.0']]);
            $before = file_get_contents($this->root.'/lab-candidates.json');
            $this->artisan('lab:install-candidate', ['package' => $repo, 'commit' => self::NEXT])
                ->expectsOutputToContain('Cannot verify')->assertFailed();
            $this->assertSame($before, file_get_contents($this->root.'/lab-candidates.json'));
        }
        Process::assertNothingRan();
    }

    public function test_npm_fixture_tarballs_with_the_same_filename_keep_and_restore_exact_prior_bytes(): void
    {
        $tarball = $this->root.'/sign/candidates/previous.tgz';
        File::put($tarball, "old tarball\x00exact bytes");
        $previous = ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-sign-ui', 'commit' => self::OLD, 'original' => '',
            'kind' => 'fixture-tarball', 'tarball' => $tarball, 'version' => '0.4.0', 'integrity' => 'sha512-old', 'owner_metadata' => ['keep' => true]];
        $this->writeState(['fancy-sign-ui' => $previous]);
        $this->fakeInstall(self::NEXT, '@particle-academy/fancy-sign-ui');
        $installer = app(CandidateInstaller::class);
        $installer->install('fancy-sign-ui', self::NEXT);
        $middle = $installer->state()['fancy-sign-ui'];
        $middleBytes = file_get_contents($middle['tarball']);
        $this->fakeInstall(str_repeat('d', 40), '@particle-academy/fancy-sign-ui');
        $installer->install('fancy-sign-ui', str_repeat('d', 40));
        $last = $installer->state()['fancy-sign-ui'];
        $this->assertSame(basename($middle['tarball']), basename($last['tarball']));
        $this->assertNotSame($middle['tarball'], $last['tarball']);
        $installer->restore('fancy-sign-ui');
        $this->assertSame($middle, $installer->state()['fancy-sign-ui']);
        $this->assertSame($middleBytes, file_get_contents($middle['tarball']));
        $installer->restore('fancy-sign-ui');
        $this->assertSame($previous, $installer->state()['fancy-sign-ui']);
        $this->assertSame("old tarball\x00exact bytes", file_get_contents($tarball));
    }

    public function test_candidate_operations_serialize_the_shared_state_across_real_processes(): void
    {
        $script = base_path('tests/Support/fixture-candidate-operation.php');
        $first = new ChildProcess([PHP_BINARY, $script, $this->root, 'fancy-sign-php', self::NEXT, 'first'], base_path());
        $second = new ChildProcess([PHP_BINARY, $script, $this->root, 'fine-print', str_repeat('d', 40), 'second'], base_path());
        try {
            $first->start();
            $deadline = microtime(true) + 10;
            while (! is_file($this->root.'/first.started') && $first->isRunning() && microtime(true) < $deadline) {
                usleep(20000);
            }
            $this->assertFileExists($this->root.'/first.started', $this->workerMessage($first, 'first'));
            $second->start();
            usleep(400000);
            $this->assertFileDoesNotExist($this->root.'/second.started', 'The second installer must not enter its transaction while the first holds the lock. '.$this->workerMessage($second, 'second'));
            File::put($this->root.'/release-first', 'go');
            $first->wait();
            $second->wait();
            $this->assertSame(0, $first->getExitCode(), $this->workerMessage($first, 'first'));
            $this->assertSame(0, $second->getExitCode(), $this->workerMessage($second, 'second'));
            $state = app(CandidateInstaller::class)->state();
            $this->assertSame(self::NEXT, $state['fancy-sign-php']['commit']);
            $this->assertSame(str_repeat('d', 40), $state['fine-print']['commit']);
            $this->assertSame(['commit' => self::OLD], $state['untouched-package']);
        } finally {
            File::put($this->root.'/release-first', 'go');
            $beforeStop = ['first' => $this->workerState($first, 'first'), 'second' => $this->workerState($second, 'second')];
            $first->stop(0);
            $second->stop(0);
            $afterStop = ['first' => $this->workerState($first, 'first'), 'second' => $this->workerState($second, 'second')];
            File::put($this->root.'/worker-evidence.json', json_encode(['before_stop' => $beforeStop, 'after_stop' => $afterStop], JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
            foreach ($afterStop as $role => $state) {
                File::put($this->root.'/'.$role.'.stdout.log', $state['stdout']);
                File::put($this->root.'/'.$role.'.stderr.log', $state['stderr']);
            }
        }
    }

    private function workerMessage(ChildProcess $process, string $role): string
    {
        return (string) json_encode($this->workerState($process, $role), JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    private function workerState(ChildProcess $process, string $role): array
    {
        $phases = [];
        $path = $this->root.'/'.$role.'.phases.jsonl';
        foreach (is_file($path) ? file($path, FILE_IGNORE_NEW_LINES) : [] as $line) {
            $phase = json_decode($line, true);
            if (is_array($phase)) {
                $phases[] = $phase;
            }
        }
        $started = $process->isStarted();

        return ['observed_at' => microtime(true), 'pid' => $started ? $process->getPid() : null,
            'status' => $process->getStatus(), 'running' => $process->isRunning(), 'exit' => $started ? $process->getExitCode() : null,
            'stdout' => $started ? $process->getOutput() : '', 'stderr' => $started ? $process->getErrorOutput() : '', 'phases' => $phases];
    }

    public function test_history_describes_the_actual_predecessor_and_refuses_legacy_empty_originals(): void
    {
        $this->assertSame('(unknown; restore refused)', FixtureCandidateHistory::restoreLabel($this->previous));
        app(CandidateInstaller::class)->install('fancy-sign-php', self::NEXT);
        $this->assertSame(self::OLD, FixtureCandidateHistory::restoreLabel(app(CandidateInstaller::class)->state()['fancy-sign-php']));
    }

    public function test_failed_state_publication_does_not_remove_either_candidate(): void
    {
        $installer = app(CandidateInstaller::class);
        $installer->install('fancy-sign-php', self::NEXT);
        $current = $installer->state()['fancy-sign-php'];
        $state = file_get_contents($this->root.'/lab-candidates.json');
        File::partialMock()->shouldReceive('replace')->once()->andThrow(new \RuntimeException('state write refused'));
        $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', '--restore' => true])->assertFailed();
        $this->assertSame($state, file_get_contents($this->root.'/lab-candidates.json'));
        $this->assertFileExists($current['path'].'/new-code.php');
        $this->assertFileExists($this->previous['path'].'/src/Signer.php');
    }

    public function test_tampered_history_cannot_change_the_previous_candidate_identity(): void
    {
        $installer = app(CandidateInstaller::class);
        $installer->install('fancy-sign-php', self::NEXT);
        $state = $installer->state();
        $state['fancy-sign-php']['restore']['previous']['name'] = 'particle-academy/another-package';
        $this->writeState($state);
        $before = file_get_contents($this->root.'/lab-candidates.json');
        $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', '--restore' => true])->assertFailed();
        $this->assertSame($before, file_get_contents($this->root.'/lab-candidates.json'));
    }

    public function test_direct_fixture_removal_cannot_bypass_verified_restore(): void
    {
        try {
            (new SidecarCandidates($this->root))->restore($this->previous);
            $this->fail('A direct restore must not delete candidate bytes.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('nothing was removed', $e->getMessage());
        }
        $this->assertFileExists($this->previous['path'].'/src/Signer.php');
    }

    public function test_malformed_restore_history_refuses_without_replacing_the_current_entry(): void
    {
        $installer = app(CandidateInstaller::class);
        $installer->install('fancy-sign-php', self::NEXT);
        $state = $installer->state();
        foreach ([false, [], ['version' => 1], ['version' => 2, 'previous' => null, 'artifact' => null],
            ['version' => 1, 'previous' => null, 'artifact' => ['sha256' => 'x']],
            ['version' => 1, 'previous' => $this->previous, 'artifact' => []]] as $invalid) {
            $state['fancy-sign-php']['restore'] = $invalid;
            $this->writeState($state);
            $before = file_get_contents($this->root.'/lab-candidates.json');
            $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', '--restore' => true])->assertFailed();
            $this->assertSame($before, file_get_contents($this->root.'/lab-candidates.json'));
            $this->assertFileExists($this->previous['path'].'/src/Signer.php');
        }
    }

    public function test_a_state_writer_that_silently_does_nothing_cannot_report_install_success(): void
    {
        $before = file_get_contents($this->root.'/lab-candidates.json');
        File::partialMock()->shouldReceive('replace')->once()->andReturnNull();
        $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', 'commit' => self::NEXT])
            ->expectsOutputToContain('could not be verified after writing')->assertFailed();
        $this->assertSame($before, file_get_contents($this->root.'/lab-candidates.json'));
        $this->assertFileExists($this->previous['path'].'/src/Signer.php');
    }

    public function test_directory_links_are_refused_without_traversing_or_deleting_their_target(): void
    {
        File::ensureDirectoryExists($this->root.'/outside');
        File::put($this->root.'/outside/precious.txt', 'preserve');
        $linked = @symlink($this->root.'/outside', $this->previous['path'].'/linked-directory');
        if (! $linked && PHP_OS_FAMILY === 'Windows') {
            $junction = new ChildProcess(['cmd.exe', '/d', '/c', 'mklink', '/J',
                str_replace('/', '\\', $this->previous['path'].'/linked-directory'), str_replace('/', '\\', $this->root.'/outside')]);
            $linked = $junction->run() === 0;
        }
        if (! $linked) {
            $this->markTestSkipped('This host does not permit directory symlinks.');
        }
        $before = file_get_contents($this->root.'/lab-candidates.json');
        $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', 'commit' => self::NEXT])->assertFailed();
        $this->assertSame($before, file_get_contents($this->root.'/lab-candidates.json'));
        $this->assertSame('preserve', file_get_contents($this->root.'/outside/precious.txt'));
        Process::assertNothingRan();
    }

    public function test_changing_any_predecessor_metadata_invalidates_restore(): void
    {
        $installer = app(CandidateInstaller::class);
        $installer->install('fancy-sign-php', self::NEXT);
        $original = $installer->state();
        foreach (['commit' => str_repeat('d', 40), 'branch' => 'different-branch', 'owner_metadata' => ['retain' => false]] as $key => $value) {
            $state = $original;
            $state['fancy-sign-php']['restore']['previous'][$key] = $value;
            $this->writeState($state);
            $before = file_get_contents($this->root.'/lab-candidates.json');
            $this->artisan('lab:install-candidate', ['package' => 'fancy-sign-php', '--restore' => true])->assertFailed();
            $this->assertSame($before, file_get_contents($this->root.'/lab-candidates.json'));
        }
    }

    private function writeState(array $state): void
    {
        File::put($this->root.'/lab-candidates.json', json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n");
    }

    public function test_expression_swaps_preserve_and_restore_both_artifacts_without_shared_installs(): void
    {
        config(['lab.template.root' => $this->root.'/template']);
        $this->writeState([]);
        $this->fakeInstall(self::OLD, 'particle-academy/fancy-expr');
        $installer = new CandidateInstaller($this->root);
        $installer->install('fancy-expr', self::OLD);
        $previous = $installer->state()['fancy-expr'];
        $history = new FixtureCandidateHistory($this->root.'/template/candidates');
        $before = $history->snapshot($previous);
        $this->fakeInstall(self::NEXT, 'particle-academy/fancy-expr');
        $installer->install('fancy-expr', self::NEXT);
        $current = $installer->state()['fancy-expr'];
        $this->assertNotSame($previous['path'], $current['path']);
        $this->assertNotSame($previous['npm']['tarball'], $current['npm']['tarball']);
        $this->assertSame($before, $history->snapshot($previous));
        $this->assertSame(self::NEXT, $current['commit']);
        $this->assertSame('@particle-academy/fancy-expr', $current['npm']['name']);
        $installer->restore('fancy-expr');
        $this->assertSame($previous, $installer->state()['fancy-expr']);
        $this->assertSame($before, $history->snapshot($previous));
        $this->assertFileExists($current['npm']['tarball']);
        Process::assertRan(fn (PendingProcess $process): bool => in_array('ci', (array) $process->command, true)
            ? in_array('--ignore-scripts', (array) $process->command, true) : false);
    }

    public function test_graph_swaps_restore_the_exact_predecessor_and_refuse_changed_previous_bytes(): void
    {
        config(['lab.agent_chat.root' => $this->root.'/agent-chat']);
        $this->writeState(['untouched-package' => ['commit' => self::OLD]]);
        $original = File::get($this->root.'/lab-candidates.json');
        $this->fakeInstall(self::OLD, 'particle-academy/prism-graph');
        $installer = new CandidateInstaller($this->root);
        $installer->install('prism-graph', self::OLD, alias: '0.4.0');
        $previous = $installer->state()['prism-graph'];
        $this->assertSame('0.4.0', $previous['as'] ?? null);
        $history = new FixtureCandidateHistory($this->root.'/agent-chat/candidates');
        $bytes = $history->snapshot($previous);
        $this->fakeInstall(self::NEXT, 'particle-academy/prism-graph');
        $installer->install('prism-graph', self::NEXT);
        $current = $installer->state()['prism-graph'];
        $this->assertNotSame($previous['path'], $current['path']);
        $this->assertSame($bytes, $history->snapshot($previous));
        $state = File::get($this->root.'/lab-candidates.json');
        File::append($previous['path'].'/new-code.php', '// changed predecessor');
        try {
            $installer->restore('prism-graph');
            $this->fail('Changed predecessor bytes were restored.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('previous candidate bytes', $error->getMessage());
        }
        $this->assertSame($state, File::get($this->root.'/lab-candidates.json'));
        File::put($previous['path'].'/new-code.php', 'new candidate bytes');
        $installer->restore('prism-graph');
        $this->assertSame($previous, $installer->state()['prism-graph']);
        $this->assertSame($bytes, $history->snapshot($previous));
        $this->assertFileExists($current['path'].'/new-code.php');
        $installer->restore('prism-graph');
        $this->assertSame(['untouched-package' => ['commit' => self::OLD]], $installer->state());
        $this->assertSame($original, File::get($this->root.'/lab-candidates.json'));
        Process::assertNotRan(static fn (PendingProcess $process): bool => str_contains(strtolower((string) ((array) $process->command)[0]), 'composer'));
    }

    public function test_an_unversioned_graph_refuses_during_install_without_an_explicit_alias(): void
    {
        config(['lab.agent_chat.root' => $this->root.'/agent-chat']);
        $this->writeState([]);
        $before = File::get($this->root.'/lab-candidates.json');
        $this->fakeInstall(self::NEXT, 'particle-academy/prism-graph', null);
        try {
            (new CandidateInstaller($this->root))->install('prism-graph', self::NEXT);
            $this->fail('An unversioned graph was selected without an alias.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('--as=X.Y.Z', $error->getMessage());
        }
        $this->assertSame($before, File::get($this->root.'/lab-candidates.json'));
        (new CandidateInstaller($this->root))->install('prism-graph', self::NEXT, alias: '0.4.0');
        $this->assertSame('0.4.0', AgentChatGraphCandidate::selected()['version']);
    }

    public function test_an_alias_cannot_disagree_with_the_graph_commits_declared_version(): void
    {
        config(['lab.agent_chat.root' => $this->root.'/agent-chat']);
        $this->writeState([]);
        $before = File::get($this->root.'/lab-candidates.json');
        $this->fakeInstall(self::NEXT, 'particle-academy/prism-graph', null, '0.5.0');
        try {
            (new CandidateInstaller($this->root))->install('prism-graph', self::NEXT, alias: '0.4.0');
            $this->fail('An alias concealed the commit version.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('version', $error->getMessage());
        }
        $this->assertSame($before, File::get($this->root.'/lab-candidates.json'));
    }

    private function fakeInstall(string $commit = self::NEXT, string $name = 'particle-academy/fancy-sign', ?string $version = '0.4.0', ?string $manifestVersion = null): void
    {
        Process::fake(function (PendingProcess $process) use ($commit, $name, $version, $manifestVersion) {
            $command = (array) $process->command;
            if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
                return $metadata;
            }
            if (in_array('--version', $command, true)) {
                return Process::result("11.19.1\n");
            }
            if (in_array('fetch', $command, true)) {
                $tree = (string) $process->path;
                File::ensureDirectoryExists($tree.'/.git');
                File::put($tree.'/composer.json', json_encode(['name' => $name] + ($manifestVersion === null ? [] : ['version' => $manifestVersion])));
                if ($version !== null) {
                    File::put($tree.'/CHANGELOG.md', "## [{$version}]\n");
                }
                File::put($tree.'/new-code.php', 'new candidate bytes');
                File::put($tree.'/package-lock.json', '{}');
            }
            if (in_array('pack', $command, true)) {
                $destination = $command[array_search('--pack-destination', $command, true) + 1];
                $packName = $name === 'particle-academy/fancy-expr' ? '@particle-academy/fancy-expr' : $name;
                $pack = NpmPackFixture::make($destination.'/same-version.tgz', $packName, '0.4.0', ['candidate.txt' => 'packed bytes '.$commit]);

                return Process::result(json_encode([$pack]));
            }

            return Process::result(in_array('rev-parse', $command, true) ? $commit : '');
        });
    }
}
