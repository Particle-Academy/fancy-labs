<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\KitSite\KitSiteCandidates;
use App\Lab\KitSite\KitSiteHost;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PharData;
use RuntimeException;
use Tests\Support\ScopedGitFixture;
use Tests\TestCase;

final class NpmCandidateEntryTest extends TestCase
{
    private const NAME = '@particle-academy/react-fancy';

    private const SHA = '0123456789abcdef0123456789abcdef01234567';

    private string $base;

    private array $commands = [];

    private array $packedFiles = [];

    private array $extraManifest = [];

    private string $name = self::NAME;

    private ?string $packedIntegrity = null;

    private string $npmVersion = '12.2.3';

    private string $sourceHead = self::SHA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = str_replace('\\', '/', storage_path('framework/testing/npm-entries-'.bin2hex(random_bytes(6))));
        File::ensureDirectoryExists($this->base.'/node_modules/'.self::NAME.'/dist');
        File::put($this->base.'/package.json', json_encode(['dependencies' => [self::NAME => '^6.33.1']]));
        $this->lock('https://registry.npmjs.org/react-fancy-6.33.1.tgz');
        File::put($this->base.'/node_modules/'.self::NAME.'/package.json', json_encode($this->manifest()));
        File::put($this->base.'/node_modules/'.self::NAME.'/dist/index.js', 'working released bytes');
        File::put($this->base.'/candidates.json', '{"unrelated":{"commit":"keep-this"}}');
        config(['lab.certify.candidates' => $this->base.'/candidates.json', 'lab.kit_site.npm' => 'npm']);
        Process::fake(fn (PendingProcess $process) => $this->fakeProcess($process));
        Process::preventStrayProcesses();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    public function test_missing_dist_is_refused_before_shared_install_or_candidate_selection(): void
    {
        $this->assertRefusedWithoutChanges('dist/index.js');
    }

    private function assertRefusedWithoutChanges(string $missing): void
    {
        $before = $this->snapshot();
        $failure = null;
        try {
            (new CandidateInstaller($this->base))->install('react-fancy', self::SHA);
        } catch (RuntimeException $error) {
            $failure = $error;
        }
        $this->assertNotNull($failure, 'An unbuilt Git candidate was accepted.');
        $this->assertStringContainsString($missing, $failure->getMessage());
        $this->assertSame($before, $this->snapshot(), 'Refusal must preserve the working package, lock, manifest and registry.');
        $this->assertSame([], array_values(array_filter($this->commands, fn (array $call) => $call[0] === $this->base && in_array('install', $call[1], true))));
    }

    public function test_a_missing_conditional_export_is_refused_even_if_main_was_built(): void
    {
        $this->packedFiles = ['dist/index.js' => 'built root'];
        $this->extraManifest = ['exports' => ['.' => ['import' => './dist/index.js', 'require' => './dist/index.cjs']]];
        $this->assertRefusedWithoutChanges('dist/index.cjs');
    }

    public function test_a_built_script_free_git_candidate_keeps_the_existing_install_and_commit_readback_contract(): void
    {
        config(['lab.kit_site.npm' => 'configured-safe-npm']);
        $this->packedFiles = ['dist/index.js' => 'built candidate'];
        $record = (new CandidateInstaller($this->base))->install('react-fancy', self::SHA);
        $this->assertSame(self::SHA, $record['reference']);
        $this->assertSame(self::SHA, (new CandidateInstaller($this->base))->state()['react-fancy']['commit']);
        $this->assertSame(['commit' => 'keep-this'], (new CandidateInstaller($this->base))->state()['unrelated']);
        $this->assertSame('built candidate', File::get($this->base.'/node_modules/'.self::NAME.'/dist/index.js'));
        foreach ($this->commands as [, $command]) {
            $this->assertNotContains('run', $command, 'No implicit build or lifecycle execution is authorized in preflight.');
            if (in_array('pack', $command, true) || in_array('install', $command, true)) {
                $this->assertSame('configured-safe-npm', $command[0]);
                $this->assertContains('--ignore-scripts', $command);
            }
        }
        $this->assertSame([], glob($this->base.'/storage/app/npm-candidate-preflight/check-*'));
    }

    public function test_an_unsupported_npm_refuses_before_fetching_or_touching_the_working_package(): void
    {
        $this->npmVersion = '11.19.0';
        $this->assertRefusedWithoutChanges('11.19.1 or later');
        $this->assertCount(1, $this->commands);
    }

    public function test_a_different_source_commit_refuses_before_packing_or_shared_install(): void
    {
        $this->sourceHead = str_repeat('f', 40);
        $this->assertRefusedWithoutChanges('does not hold the requested commit');
        $this->assertSame([], array_filter($this->commands, fn (array $call) => in_array('pack', $call[1], true)));
    }

    public function test_site_project_candidate_is_not_selected_when_a_successful_build_packs_no_entry(): void
    {
        config(['lab.kit_site.root' => $this->base.'/kit-site']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('dist/index.js');
        try {
            (new KitSiteCandidates(new KitSiteHost))->install('react-fancy', self::SHA);
        } finally {
            $this->assertSame([], (new KitSiteHost)->candidates());
        }
    }

    public function test_retained_candidate_is_not_selected_when_a_successful_build_packs_no_entry(): void
    {
        $this->name = '@particle-academy/job-board';
        config(['lab.laravel_jobs.root' => $this->base.'/laravel-jobs']);
        $before = File::get($this->base.'/candidates.json');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('dist/index.js');
        try {
            (new CandidateInstaller($this->base))->install('job-board', self::SHA);
        } finally {
            $this->assertSame($before, File::get($this->base.'/candidates.json'));
        }
    }

    private function manifest(): array
    {
        return array_replace(['name' => $this->name, 'version' => '6.33.1', 'main' => './dist/index.js',
            'exports' => ['.' => ['import' => './dist/index.js']],
            'scripts' => ['prepare' => 'must never run', 'build' => 'must never run']], $this->extraManifest);
    }

    private function fakeProcess(PendingProcess $process): mixed
    {
        $command = (array) $process->command;
        $path = str_replace('\\', '/', (string) $process->path);
        $this->commands[] = [$path, $command];
        if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
            return $metadata;
        }
        if (in_array('--version', $command, true)) {
            return Process::result($this->npmVersion);
        }
        if (in_array('rev-parse', $command, true)) {
            return Process::result($this->sourceHead);
        }
        if (in_array('checkout', $command, true)) {
            File::put($path.'/package.json', json_encode($this->manifest()));
        }
        if (in_array('pack', $command, true)) {
            $destination = $command[array_search('--pack-destination', $command, true) + 1];
            $tar = $destination.'/candidate.tar';
            $archive = new PharData($tar);
            $archive->addFromString('package/package.json', json_encode($this->manifest()));
            foreach ($this->packedFiles as $relative => $bytes) {
                $archive->addFromString('package/'.$relative, $bytes);
            }
            unset($archive);
            $this->packedIntegrity = 'sha512-'.base64_encode(hash_file('sha512', $tar, true));

            return Process::result(json_encode([['name' => $this->name, 'version' => '6.33.1', 'filename' => 'candidate.tar',
                'integrity' => $this->packedIntegrity]]));
        }
        if (in_array('install', $command, true)) {
            if ($path !== $this->base) {
                File::ensureDirectoryExists($path.'/node_modules/'.$this->name);
                File::put($path.'/node_modules/'.$this->name.'/package.json', json_encode($this->manifest()));
                File::put($path.'/node_modules/.package-lock.json', json_encode(['packages' => ['node_modules/'.$this->name => ['version' => '6.33.1', 'integrity' => $this->packedIntegrity]]]));

                return Process::result();
            }
            File::deleteDirectory($this->base.'/node_modules/'.self::NAME.'/dist');
            foreach ($this->packedFiles as $relative => $bytes) {
                File::ensureDirectoryExists(dirname($this->base.'/node_modules/'.self::NAME.'/'.$relative));
                File::put($this->base.'/node_modules/'.self::NAME.'/'.$relative, $bytes);
            }
            $this->lock('git+ssh://git@github.com/Particle-Academy/react-fancy.git#'.self::SHA);
        }

        return Process::result();
    }

    private function lock(string $resolved): void
    {
        File::put($this->base.'/package-lock.json', json_encode(['lockfileVersion' => 3,
            'packages' => ['node_modules/'.self::NAME => ['version' => '6.33.1', 'resolved' => $resolved]]]));
    }

    private function snapshot(): array
    {
        $files = ['package.json', 'package-lock.json', 'candidates.json',
            'node_modules/'.self::NAME.'/package.json', 'node_modules/'.self::NAME.'/dist/index.js'];

        return array_combine($files, array_map(fn (string $file) => is_file($this->base.'/'.$file) ? File::get($this->base.'/'.$file) : null, $files));
    }
}
