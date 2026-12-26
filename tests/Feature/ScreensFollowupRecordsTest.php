<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Gc\SafePaths;
use App\Lab\Records\CliSurfaces;
use App\Lab\Sidecar\SidecarCandidates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ScreensFollowupRecordsTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->root = storage_path('framework/testing/screens-records-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root);
        foreach (['kit_site', 'sidecar', 'passkeys', 'cowork', 'agent_chat', 'fun_lab', 'sign', 'template', 'pixel', 'graph', 'map', 'screens', 'http_guard', 'connector_forward', 'laravel_jobs', 'laravel_host', 'git_adapter'] as $kind) {
            config(['lab.'.$kind.'.root' => $this->root.'/'.$kind]);
        }
        config(['lab.certify.candidates' => $this->root.'/candidates.json']);
        File::ensureDirectoryExists($this->root.'/kit_site/golden/abcdef123456');
        File::put($this->root.'/kit_site/golden/abcdef123456/build.log', 'unrelated build stays visible');
    }

    protected function tearDown(): void
    {
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public static function badSettings(): array
    {
        return [['timeout', 0], ['root', 'relative/screens']];
    }

    #[DataProvider('badSettings')]
    public function test_bad_screens_configuration_does_not_break_the_global_records_page_or_other_logs(string $key, int|string $value): void
    {
        config(['lab.screens.'.$key => $value]);
        $this->get('/records/kit-host')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('goldens.0.key', 'abcdef123456'));
        self::assertSame('unrelated build stays visible', $this->get('/records/kit-host/abcdef123456/build-log')->assertOk()->getContent());
    }

    public function test_relative_screens_root_is_refused_by_the_candidate_installer_before_a_directory_can_be_created(): void
    {
        config(['lab.screens.root' => 'relative/screens']);
        $failure = null;
        try {
            (new SidecarCandidates)->root('fancy-screens');
        } catch (RuntimeException $error) {
            $failure = $error->getMessage();
        }
        self::assertNotNull($failure, 'Candidate root lookup must reject a relative Screens root.');
        self::assertStringContainsString('absolute local directory', $failure);
        self::assertNotContains('relative/screens/candidates', SidecarCandidates::candidateRoots());
    }

    public function test_both_retained_consumer_logs_are_listed_and_served_at_the_actual_twenty_four_character_key(): void
    {
        $key = str_repeat('a', 24);
        $dir = $this->root.'/screens/fixture/'.$key;
        File::ensureDirectoryExists($dir.'/adapter');
        File::put($dir.'/build.log', 'main consumer build');
        File::put($dir.'/adapter/build.log', 'optional adapter build');
        File::put($dir.'/.fixture.json', '{}');
        $this->get('/records/kit-host')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sidecar_hosts.0.build_log_url', '/records/kit-host/'.$key.'/build-log')
            ->where('sidecar_hosts.0.adapter_build_log_url', '/records/kit-host/'.$key.'/adapter-build-log'));
        self::assertSame('main consumer build', $this->get('/records/kit-host/'.$key.'/build-log')->assertOk()->getContent());
        self::assertSame('optional adapter build', $this->get('/records/kit-host/'.$key.'/adapter-build-log')->assertOk()->getContent());
        self::assertSame('build-log', CliSurfaces::classify('screens-host', 'fixture/'.$key.'/adapter/build.log')['type'] ?? null);
        $this->get('/records/kit-host/'.str_repeat('b', 24).'/adapter-build-log')->assertNotFound();
        $this->get('/records/kit-host/..%2F..%2Fsecrets/adapter-build-log')->assertNotFound();
    }

    public function test_an_adapter_junction_does_not_expose_an_outside_build_log(): void
    {
        $key = str_repeat('a', 24);
        $dir = $this->root.'/screens/fixture/'.$key;
        $outside = $this->root.'/outside';
        File::ensureDirectoryExists($dir);
        File::ensureDirectoryExists($outside);
        File::put($outside.'/build.log', 'outside bytes stay private');
        File::put($dir.'/.fixture.json', '{}');
        $process = new Process([(string) config('lab.lanes.node'), '-e',
            'require("node:fs").symlinkSync(process.argv[1],process.argv[2],"junction")', $outside, $dir.'/adapter']);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->get('/records/kit-host')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sidecar_hosts.0.adapter_build_log_url', null));
        $this->get('/records/kit-host/'.$key.'/adapter-build-log')->assertNotFound();
        self::assertSame('outside bytes stay private', File::get($outside.'/build.log'));
    }
}
