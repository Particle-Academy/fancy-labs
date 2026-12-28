<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\LabCertification;
use App\Lab\Lanes\LabRuns;
use App\Lab\LaravelHost\LaravelHostRunner;
use App\Lab\Sidecar\SidecarHost;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class CoursesFinePrintCandidateTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private array $writer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/courses-peer-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root.'/writer/src');
        File::put($this->root.'/writer/composer.json', json_encode(['name' => 'particle-academy/fine-print', 'version' => '0.9.0']));
        File::put($this->root.'/writer/src/Writer.php', '<?php namespace ProofFinePrint; final class Writer {}');
        $this->writer = ['kind' => 'host-path', 'ecosystem' => 'packagist', 'name' => 'particle-academy/fine-print',
            'version' => '0.9.0', 'commit' => str_repeat('a', 40), 'path' => $this->root.'/writer'];
        $this->writer['artifact'] = (new FixtureCandidateHistory($this->root))->snapshot($this->writer);
        config(['lab.certify.candidates' => $this->root.'/state.json', 'lab.kit_site.starter' => base_path(), 'lab.kit_site.root' => $this->root.'/kit']);
        $this->state();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_the_courses_host_requires_and_records_the_selected_writer(): void
    {
        $this->state($this->writer);
        $host = SidecarHost::forLaravelHost('laravel-courses', $this->root.'/host');
        $this->assertSame(str_repeat('a', 40), $host->labCandidatesRecord()['fine-print']['commit'] ?? null);
        $this->assertContains('particle-academy/fine-print:dev-lab-candidate as 0.9.0', $host->composerRequirements());
        $this->assertContains('particle-academy/laravel-courses:dev-lab-candidate', $host->composerRequirements());
    }

    public function test_selection_restore_and_unrelated_candidates_do_not_share_or_change_the_wrong_cache(): void
    {
        $host = SidecarHost::forLaravelHost('laravel-courses', $this->root.'/host');
        $plain = $host->key();
        $this->state($this->writer);
        $selected = $host->key();
        $this->assertNotSame($plain, $selected);
        $other = $this->writer;
        $other['commit'] = str_repeat('b', 40);
        $this->state($other);
        $this->assertNotSame($selected, $host->key());
        $this->state($this->writer);
        $this->assertSame($selected, $host->key());
        $this->assertArrayNotHasKey('fine-print', SidecarHost::forLaravelHost('fancy-live', $this->root)->labCandidatesRecord());
        $this->state();
        $this->assertSame($plain, $host->key());
        $this->assertCount(1, $host->composerRequirements());
    }

    public function test_a_malformed_selected_writer_refuses_instead_of_falling_back(): void
    {
        $this->state(['kind' => 'wrong', 'name' => 'particle-academy/fine-print']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('fine-print');
        SidecarHost::forLaravelHost('laravel-courses', $this->root)->key();
    }

    public function test_changed_candidate_bytes_refuse_without_mutating_registry_or_restore_history(): void
    {
        $this->state($this->writer);
        $before = File::get($this->root.'/state.json');
        File::append($this->writer['path'].'/src/Writer.php', ' // changed');
        try {
            SidecarHost::forLaravelHost('laravel-courses', $this->root)->key();
            $this->fail('A changed candidate was accepted.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('fine-print', $e->getMessage());
        }
        $this->assertSame($before, File::get($this->root.'/state.json'));
    }

    public static function provenance(): array
    {
        $cases = [];
        foreach (['fine-print', 'fancy-template', 'fancy-expr'] as $repo) {
            foreach (['selected' => 'pass', 'released' => 'fail', 'missing' => 'fail', 'tampered' => 'fail'] as $mode => $outcome) {
                $cases[$repo.' '.$mode] = [$mode, $outcome, $repo];
            }
        }

        return $cases;
    }

    #[DataProvider('provenance')]
    public function test_the_runner_fails_when_the_selected_writer_did_not_run(string $mode, string $outcome, string $repo): void
    {
        Queue::fake();
        if ($repo !== 'fine-print') {
            config(['lab.template.root' => $this->root.'/template']);
            $this->writer['name'] = 'particle-academy/'.$repo;
            $this->writer['path'] = $this->root.'/template/candidates/'.$repo;
            File::ensureDirectoryExists($this->writer['path'].'/src');
            File::put($this->writer['path'].'/composer.json', json_encode(['name' => $this->writer['name']]));
            File::put($this->writer['path'].'/src/Writer.php', '<?php namespace ProofFinePrint; final class Writer {}');
            if ($repo === 'fancy-expr') {
                $pack = NpmPackFixture::make($this->root.'/template/candidates/expr.tgz', '@particle-academy/fancy-expr', $this->writer['version']);
                $this->writer['npm'] = ['kind' => 'fixture-tarball', 'name' => '@particle-academy/fancy-expr', 'version' => $this->writer['version'],
                    'tarball' => $this->root.'/template/candidates/expr.tgz', 'integrity' => $pack['integrity']];
            }
            $this->writer['artifact'] = (new FixtureCandidateHistory($this->root.'/template/candidates'))->snapshot($this->writer);
        }
        $this->state($this->writer, $repo);
        $hostDir = $this->root.'/host';
        File::ensureDirectoryExists($hostDir.'/vendor/composer');
        File::copyDirectory($this->writer['path'], $hostDir.'/vendor/'.$this->writer['name']);
        if ($mode === 'tampered') {
            File::append($hostDir.'/vendor/'.$this->writer['name'].'/src/Writer.php', ' // wrong code');
        }
        $packages = [['name' => 'particle-academy/laravel-courses', 'version' => '0.4.0',
            'source' => ['url' => 'https://github.com/Particle-Academy/laravel-courses', 'reference' => str_repeat('c', 40)],
            'autoload' => ['psr-4' => ['ProofCourses\\' => 'src/']]],
            ['name' => $this->writer['name'], 'version' => '0.9.0',
                'dist' => ['type' => 'path', 'url' => $this->writer['path'], 'reference' => 'path-reference'],
                'autoload' => ['psr-4' => ['ProofFinePrint\\' => 'src/']]]];
        if ($mode === 'released') {
            unset($packages[1]['dist']);
            $packages[1]['source'] = ['url' => 'https://github.com/Particle-Academy/'.$repo, 'reference' => str_repeat('b', 40)];
        }
        File::put($hostDir.'/composer.lock', json_encode(['packages' => $packages]));
        File::put($hostDir.'/vendor/composer/installed.json', json_encode(['packages' => $packages]));
        File::put($hostDir.'/lab-candidates.json', json_encode(SidecarHost::forLaravelHost('laravel-courses')->labCandidatesRecord()));
        $host = new class($hostDir) extends SidecarHost
        {
            public function __construct(private string $dir)
            {
                parent::__construct(null, 'laravel-courses');
            }

            public function ensure(?callable $say = null): array
            {
                return ['dir' => $this->dir, 'key' => 'control', 'starter_commit' => str_repeat('d', 40), 'built_at' => 'fixture',
                    'candidate' => $this->labCandidatesRecord()['laravel-courses']];
            }
        };
        $runner = new class($host, $mode, base_path('tests/Fixtures/laravel-host/laravel-courses/run-good.json')) extends LaravelHostRunner
        {
            public function __construct(SidecarHost $host, private string $mode, private string $fixture)
            {
                parent::__construct($host);
            }

            public function capture(string $repo, string $hostDir, string $runDir, ?callable $say = null, string $sabotage = 'none'): array
            {
                File::ensureDirectoryExists($runDir);
                File::put($runDir.'/classes.log', "ProofCourses\\Course\n".($this->mode === 'missing' ? '' : "ProofFinePrint\\Writer\n"));

                return json_decode(File::get($this->fixture), true, flags: JSON_THROW_ON_ERROR);
            }
        };
        $row = (new LabTests)->findBySlug('laravel-courses-host-v1');
        (new LabTests)->approveAsAgent($row['id'], 'test', 'selected writer control');
        $row = (new LabTests)->findBySlug('laravel-courses-host-v1');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'laravel-courses-v1']], reviewPolicy: 'checks');
        $before = File::get($this->root.'/state.json');
        $report = $runner->run($run['lanes'][0]['id'], LabTest::fromRow($row));
        $this->assertSame($outcome, $report->structural->outcome->value, json_encode($report->detail));
        if ($outcome === 'fail') {
            $this->assertStringContainsString($repo, json_encode($report->detail['failures']));
        } else {
            $this->assertSame(str_repeat('a', 40), array_column($report->detail['used_packages'], 'reference', 'repo')[$repo]);
        }
        $persisted = (new \ReflectionMethod(RunLaneJob::class, 'used'))->invoke(new RunLaneJob($run['lanes'][0]['id']),
            ['instrument' => LaravelHostRunner::KIND], $report->detail);
        if ($outcome === 'fail') {
            $this->assertArrayNotHasKey($repo, array_column($persisted, 'reference', 'repo'), 'Rejected candidate bytes cannot regain persisted certification credit.');
        } else {
            $this->assertSame(str_repeat('a', 40), array_column($persisted, 'reference', 'repo')[$repo] ?? null);
            DB::table('lab_runs')->where('id', $run['id'])->update(['state' => 'done', 'finished_at' => now()]);
            DB::table('lab_lanes')->where('id', $run['lanes'][0]['id'])->update(['status' => 'clean', 'structural_outcome' => 'pass',
                'semantic_outcome' => 'pass', 'used' => json_encode($persisted), 'report' => json_encode($report->detail), 'finished_at' => now()]);
            $plan = (new LabCertification)->evaluate($repo, '0.9.0', str_repeat('a', 40));
            $this->assertSame([], $plan['refusals'], json_encode($plan['refusals']));
            $this->assertNotNull($plan['certificate'], 'Matching measured usage satisfies the read-only certification plan.');
            File::append($hostDir.'/vendor/'.$this->writer['name'].'/src/Writer.php', ' // changed after capture');
            $changed = (new \ReflectionMethod(RunLaneJob::class, 'used'))->invoke(new RunLaneJob($run['lanes'][0]['id']),
                ['instrument' => LaravelHostRunner::KIND], $report->detail);
            $this->assertArrayNotHasKey($repo, array_column($changed, 'reference', 'repo'), 'Bytes changed after capture cannot earn credit.');
        }
        $this->assertSame(0, $report->detail['cost_usd']);
        $this->assertSame($before, File::get($this->root.'/state.json'));
    }

    private function state(?array $writer = null, string $repo = 'fine-print'): void
    {
        $state = ['laravel-courses' => ['kind' => 'host-path', 'name' => 'particle-academy/laravel-courses',
            'path' => $this->root.'/courses', 'commit' => str_repeat('c', 40)], 'unrelated' => ['kind' => 'stale']];
        if ($writer !== null) {
            $state[$repo] = $writer;
        }
        File::put($this->root.'/state.json', json_encode($state));
    }
}
