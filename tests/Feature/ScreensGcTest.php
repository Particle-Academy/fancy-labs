<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Gc\LabGc;
use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\LabRuns;
use App\Lab\Screens\ScreensBriefs;
use App\Lab\Screens\ScreensRunner;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ScreensGcTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private string $previousStorage;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->previousStorage = storage_path();
        $this->root = str_replace('\\', '/', sys_get_temp_dir()).'/screens-gc-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->root.'/app/screens');
        $this->app->useStoragePath($this->root);
        foreach (['kit_site', 'sidecar', 'passkeys', 'cowork', 'agent_chat', 'fun_lab', 'sign', 'template', 'pixel', 'graph', 'screens', 'http_guard', 'connector_forward', 'laravel_jobs', 'laravel_host', 'git_adapter'] as $kind) {
            config(['lab.'.$kind.'.root' => $this->root.'/app/'.$kind]);
        }
        config(['lab.certify.candidates' => $this->root.'/app/candidates.json', 'lab.gc.cache_idle_days' => 7]);
        File::put($this->root.'/app/candidates.json', '{}');
    }

    protected function tearDown(): void
    {
        $this->app->useStoragePath($this->previousStorage);
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    private function fixture(string $key, int $days): string
    {
        $dir = $this->root.'/app/screens/fixture/'.$key;
        File::ensureDirectoryExists($dir.'/adapter');
        File::put($dir.'/adapter/build.log', 'retained fixture');
        $at = time() - $days * 86400;
        touch($dir.'/adapter/build.log', $at);
        touch($dir.'/adapter', $at);
        touch($dir, $at);

        return $dir;
    }

    private function unfinished(string $parent = 'running', string $lane = 'running', bool $finished = false): void
    {
        $tests = new LabTests;
        $row = $tests->findBySlug(ScreensBriefs::SLUG);
        $tests->approveAsAgent($row['id'], 'agent:unit-gc', 'Private SQLite GC fixture only.');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => ScreensRunner::REFERENCE]], reviewPolicy: 'checks');
        DB::table('lab_runs')->where('id', $run['id'])->update(['state' => $parent, 'finished_at' => $parent === 'done' ? now() : null]);
        DB::table('lab_lanes')->where('id', $run['lanes'][0]['id'])->update(['status' => $lane, 'finished_at' => $finished ? now() : null]);
    }

    public function test_idle_screens_fixtures_follow_existing_age_and_newest_retention_rules(): void
    {
        $old = $this->fixture(str_repeat('a', 24), 30);
        $new = $this->fixture(str_repeat('b', 24), 1);
        $gc = app(LabGc::class);
        self::assertContains($old, array_column($gc->plan(usage: false)['remove'], 'path'));
        self::assertContains('app/screens', LabGc::USAGE['Build caches']);
        $gc->sweep('manual', 'unit-gc');
        self::assertDirectoryDoesNotExist($old);
        self::assertFileExists($new.'/adapter/build.log');
    }

    public static function unfinishedRuns(): array
    {
        return [['queued', 'queued', false], ['running', 'running', false], ['done', 'running', false], ['done', 'running', true], ['done', 'clean', false], ['running', 'clean', true]];
    }

    #[DataProvider('unfinishedRuns')]
    public function test_an_unfinished_screens_run_keeps_its_fixture_even_before_it_records_project_dir(string $parent, string $lane, bool $finished): void
    {
        $old = $this->fixture(str_repeat('a', 24), 30);
        $this->fixture(str_repeat('b', 24), 1);
        self::assertContains($old, array_column(app(LabGc::class)->plan(usage: false)['remove'], 'path'));
        $this->unfinished($parent, $lane, $finished);
        app(LabGc::class)->sweep('manual', 'unit-gc');
        self::assertFileExists($old.'/adapter/build.log');
    }

    public static function busyLocks(): array
    {
        return [['fixture.lock'], ['candidates.json.lock']];
    }

    #[DataProvider('busyLocks')]
    public function test_a_real_build_or_candidate_transaction_lock_keeps_the_fixture_and_unpublished_candidate(string $name): void
    {
        $old = $this->fixture(str_repeat('a', 24), 30);
        $this->fixture(str_repeat('b', 24), 1);
        $artifact = $this->root.'/app/screens/candidates/install-'.str_repeat('a', 24).'/unpublished.tgz';
        File::ensureDirectoryExists(dirname($artifact));
        File::put($artifact, 'candidate install not yet committed');
        touch($artifact, time() - 30 * 86400);
        touch(dirname($artifact), time() - 30 * 86400);
        $lock = $name === 'fixture.lock' ? $this->root.'/app/screens/'.$name : $this->root.'/app/'.$name;
        $process = new Process([PHP_BINARY, '-r', '$h=fopen($argv[1],"c+b"); if(!$h||!flock($h,LOCK_EX)){exit(1);} echo "locked"; fflush(STDOUT); usleep(30000000);', $lock], $this->root);
        $process->start();
        try {
            self::assertTrue($process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'locked')));
            app(LabGc::class)->sweep('manual', 'unit-gc');
            self::assertFileExists($old.'/adapter/build.log');
            self::assertFileExists($artifact);
        } finally {
            $process->stop(1);
        }
        self::assertFileExists($lock, 'Persistent lock identities must never be removed by GC.');
    }

    public function test_a_run_admitted_after_the_preview_is_rechecked_before_the_old_fixture_is_removed(): void
    {
        $old = $this->fixture(str_repeat('a', 24), 30);
        $this->fixture(str_repeat('b', 24), 1);
        $gc = app(LabGc::class);
        $item = collect($gc->plan(usage: false)['remove'])->firstWhere('path', $old);
        self::assertNotNull($item, 'The idle fixture must initially be collectible.');
        $this->unfinished('queued', 'queued');
        $result = (new ReflectionMethod($gc, 'remove'))->invoke($gc, $item, new SafePaths($this->root), 'unit-gc', 0, 'manual');
        self::assertSame('kept', $result['result']);
        self::assertFileExists($old.'/adapter/build.log');
    }

    public function test_a_settled_run_and_non_path_registry_values_do_not_keep_idle_fixtures_forever(): void
    {
        $old = $this->fixture(str_repeat('a', 24), 30);
        $this->fixture(str_repeat('b', 24), 1);
        $this->unfinished('done', 'clean', true);
        File::put($this->root.'/app/candidates.json', '{"unselected":{"version":"","name":"a-package"}}');
        app(LabGc::class)->sweep('manual', 'unit-gc');
        self::assertDirectoryDoesNotExist($old);
    }

    public static function inconsistentParents(): array
    {
        return [['running', true], ['done', false]];
    }

    #[DataProvider('inconsistentParents')]
    public function test_inconsistent_parent_completion_is_still_unfinished(string $state, bool $finished): void
    {
        $old = $this->fixture(str_repeat('a', 24), 30);
        $this->fixture(str_repeat('b', 24), 1);
        $this->unfinished('done', 'clean', true);
        DB::table('lab_runs')->update(['state' => $state, 'finished_at' => $finished ? now() : null]);
        app(LabGc::class)->sweep('manual', 'unit-gc');
        self::assertFileExists($old.'/adapter/build.log');
    }

    public function test_an_unrelated_active_run_does_not_hold_screens_caches(): void
    {
        $old = $this->fixture(str_repeat('a', 24), 30);
        $this->fixture(str_repeat('b', 24), 1);
        $this->unfinished();
        $other = DB::table('lab_tests')->where('kind', '<>', ScreensRunner::KIND)->first();
        self::assertNotNull($other);
        DB::table('lab_runs')->update(['test_id' => $other->id]);
        app(LabGc::class)->sweep('manual', 'unit-gc');
        self::assertDirectoryDoesNotExist($old);
    }

    #[DataProvider('busyLocks')]
    public function test_a_lock_taken_after_the_preview_is_rechecked_before_removal(string $name): void
    {
        $old = $this->fixture(str_repeat('a', 24), 30);
        $this->fixture(str_repeat('b', 24), 1);
        $gc = app(LabGc::class);
        $item = collect($gc->plan(usage: false)['remove'])->firstWhere('path', $old);
        self::assertNotNull($item);
        $file = $name === 'fixture.lock' ? $this->root.'/app/screens/'.$name : $this->root.'/app/'.$name;
        $lock = fopen($file, 'c+b');
        self::assertNotFalse($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        try {
            $result = (new ReflectionMethod($gc, 'remove'))->invoke($gc, $item, new SafePaths($this->root), 'unit-gc', 0, 'manual');
            self::assertSame('kept', $result['result']);
            self::assertFileExists($old.'/adapter/build.log');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function test_a_candidate_named_after_the_preview_is_not_deleted_by_a_stale_plan(): void
    {
        $artifact = $this->root.'/app/screens/candidates/install-'.str_repeat('a', 24).'/candidate.tgz';
        File::ensureDirectoryExists(dirname($artifact));
        File::put($artifact, 'candidate bytes');
        touch($artifact, time() - 30 * 86400);
        touch(dirname($artifact), time() - 30 * 86400);
        $gc = app(LabGc::class);
        $item = collect($gc->plan(usage: false)['remove'])->firstWhere('path', dirname($artifact));
        self::assertNotNull($item);
        File::put($this->root.'/app/candidates.json', json_encode(['fancy-screens' => ['tarball' => $artifact]], JSON_THROW_ON_ERROR));
        $result = (new ReflectionMethod($gc, 'remove'))->invoke($gc, $item, new SafePaths($this->root), 'unit-gc', 0, 'manual');
        self::assertSame('kept', $result['result']);
        self::assertSame('candidate bytes', File::get($artifact));
    }
}
