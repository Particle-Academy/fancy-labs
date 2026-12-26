<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\AgentChat\AgentChatFixture;
use App\Lab\AgentChat\AgentChatRunner;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\FixtureRuntime;
use App\Lab\Certify\ReactFancyCandidate;
use App\Lab\Certify\UsedPackages;
use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitSiteHost;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\KitSite\LoadedClasses;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\TestLanes;
use App\Lab\LaravelJobs\LaravelJobsRunner;
use App\Lab\Passkeys\PasskeysFixture;
use App\Lab\Sign\SignFixture;
use App\Lab\Template\BuilderFixture;
use App\Lab\Template\TemplateBuilderRunner;
use App\Lab\Template\TemplateHost;
use App\Lab\Template\TemplateRunner;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Verdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Phar;
use PharData;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class CertificationPeerCandidateTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private string $boardBase;

    private array $boardLoaded = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->root = storage_path('framework/testing/certification-peer-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root);
        config(['lab.certify.candidates' => $this->root.'/state.json', 'lab.kit_site.root' => $this->root.'/kit']);
    }

    protected function tearDown(): void
    {
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public function test_the_template_host_selects_an_installed_fine_print_candidate(): void
    {
        $this->state(['fine-print' => $this->writer('a')]);
        $host = new TemplateHost($this->root.'/host');

        $this->assertArrayHasKey('fine-print', $host->candidates());
        $record = $host->labCandidatesRecord()['fine-print'];
        $this->assertSame(str_repeat('a', 40), $record['commit']);
        $this->assertSame('composer', $record['kind']);
        $this->assertSame($this->root.'/writer', $record['path']);
    }

    public function test_changing_or_restoring_the_writer_candidate_selects_the_corresponding_host(): void
    {
        $host = new TemplateHost($this->root.'/host');
        $release = $host->key();
        $this->state(['fine-print' => $this->writer('a')]);
        $first = $host->key();
        $this->assertNotSame($release, $first, 'The release host cannot stand in for a candidate.');
        $this->state(['fine-print' => $this->writer('b')]);
        $this->assertNotSame($first, $host->key(), 'Same version, different commit must invalidate the host.');
        $this->state(['fine-print' => $this->writer('a')]);
        $this->assertSame($first, $host->key());
        $this->state([]);
        $this->assertSame($release, $host->key());
    }

    public function test_the_template_builder_cache_includes_the_packed_react_fancy_candidate(): void
    {
        $this->assertReactCandidateChangesKey(new BuilderFixture($this->root.'/builder'));
    }

    public function test_the_agent_chat_cache_includes_the_packed_react_fancy_candidate(): void
    {
        $this->assertReactCandidateChangesKey(new AgentChatFixture($this->root.'/chat'));
    }

    public function test_the_passkeys_cache_includes_the_packed_react_fancy_candidate(): void
    {
        $this->assertReactCandidateChangesKey(new PasskeysFixture($this->root.'/passkeys'));
    }

    public function test_the_sign_cache_includes_the_packed_react_fancy_candidate(): void
    {
        $this->assertReactCandidateChangesKey(new SignFixture($this->root.'/sign'));
    }

    public function test_job_board_loads_the_selected_peer_without_changing_its_retained_runtime(): void
    {
        $entry = $this->boardRuntime();
        $history = new FixtureCandidateHistory($this->root.'/jobs/candidates');
        $before = $history->snapshot($entry);
        $state = file_get_contents(config('lab.certify.candidates'));
        File::put($this->root.'/probe.mjs', 'import {who} from "@particle-academy/job-board"; process.stdout.write(who());');
        $this->assertSame('release', $this->boardProbe());
        $peer = $this->reactCandidate('a');
        (new KitSiteHost)->saveCandidates(['react-fancy' => $peer]);

        $this->assertSame('a', $this->boardProbe(), 'Test105 must execute its selected react-fancy candidate through job-board.');
        $first = $this->boardBase;
        $used = ReactFancyCandidate::usage($first, $this->boardLoaded, ['job-board' => $entry], $peer);
        $this->assertContains(ReactFancyCandidate::NAME, $this->boardLoaded);
        $this->assertSame(str_repeat('a', 40), array_column($used, 'reference', 'repo')['react-fancy']);
        $this->assertSame(str_repeat('c', 40), array_column($used, 'reference', 'repo')['job-board']);
        (new KitSiteHost)->saveCandidates(['react-fancy' => $this->reactCandidate('b')]);
        $this->assertSame('b', $this->boardProbe());
        $this->assertNotSame($first, $this->boardBase);
        (new KitSiteHost)->saveCandidates(['react-fancy' => $peer]);
        $this->assertSame('a', $this->boardProbe());
        $this->assertSame($first, $this->boardBase, 'Restore must select the retained fixture, not rebuild it.');
        (new KitSiteHost)->saveCandidates([]);
        $this->assertSame('release', $this->boardProbe());
        $this->assertSame($entry['path'].'/runtime', $this->boardBase);
        $this->assertSame($before, $history->snapshot($entry));
        $this->assertSame($state, file_get_contents(config('lab.certify.candidates')));
    }

    public function test_job_board_keeps_non_selected_resolved_peers_and_their_dependencies(): void
    {
        $entry = $this->boardRuntime(true);
        $parent = $entry['path'].'/runtime';
        $history = new FixtureCandidateHistory($this->root.'/jobs/candidates');
        $before = $history->snapshot($entry);
        $state = file_get_contents(config('lab.certify.candidates'));
        $locks = [];
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $locks[$file] = json_decode(file_get_contents($parent.'/'.$file), true, flags: JSON_THROW_ON_ERROR)['packages'];
        }
        File::put($this->root.'/probe.mjs', 'import {who} from "@particle-academy/job-board"; process.stdout.write(who());');
        $this->assertSame('release|axios:locked|19.1.0|19.1.0', $this->boardProbe());
        $peer = $this->reactCandidate('a');
        (new KitSiteHost)->saveCandidates(['react-fancy' => $peer]);

        $this->assertSame('a|axios:locked|19.1.0|19.1.0', $this->boardProbe(), 'Only react-fancy changes; the resolved axios/react/react-dom graph must still execute.');
        $derived = $this->boardBase;
        foreach (['axios', 'axios/node_modules/follow-redirects', 'react', 'react-dom', ReactFancyCandidate::NAME.'/node_modules/retained-math'] as $package) {
            foreach (['package.json', 'index.js'] as $file) {
                $this->assertSame(hash_file('sha256', $parent.'/node_modules/'.$package.'/'.$file), hash_file('sha256', $derived.'/node_modules/'.$package.'/'.$file));
            }
        }
        $this->assertSame('preserved hidden cache', file_get_contents($derived.'/node_modules/axios/.retained/canary'));
        foreach ($locks as $file => $packages) {
            $actual = json_decode(file_get_contents($derived.'/'.$file), true, flags: JSON_THROW_ON_ERROR)['packages'];
            unset($packages[''], $packages['node_modules/'.ReactFancyCandidate::NAME], $actual[''], $actual['node_modules/'.ReactFancyCandidate::NAME]);
            $this->assertSame($packages, $actual, 'Every nonselected resolved package record must survive unchanged.');
        }
        $used = ReactFancyCandidate::usage($derived, $this->boardLoaded, ['job-board' => $entry], $peer);
        $this->assertSame(str_repeat('a', 40), array_column($used, 'reference', 'repo')['react-fancy']);
        (new KitSiteHost)->saveCandidates(['react-fancy' => $this->reactCandidate('b')]);
        $this->assertSame('b|axios:locked|19.1.0|19.1.0', $this->boardProbe());
        (new KitSiteHost)->saveCandidates(['react-fancy' => $peer]);
        $this->assertSame('a|axios:locked|19.1.0|19.1.0', $this->boardProbe());
        $this->assertSame($derived, $this->boardBase);
        $this->assertSame($before, $history->snapshot($entry));
        $this->assertSame($state, file_get_contents(config('lab.certify.candidates')));
    }

    public function test_pruned_format_one_job_board_fixtures_are_not_reused_or_deleted(): void
    {
        $entry = $this->boardRuntime(true);
        $peer = $this->reactCandidate('a');
        (new KitSiteHost)->saveCandidates(['react-fancy' => $peer]);
        $source = (new FixtureCandidateHistory($this->root.'/jobs/candidates'))->snapshot($entry);
        $key = substr(hash('sha256', json_encode(['format' => 1, 'source' => $source, 'peer' => ReactFancyCandidate::fingerprint($peer)], JSON_THROW_ON_ERROR)), 0, 20);
        $legacy = $this->root.'/jobs/fixture/'.$key;
        File::copyDirectory($entry['path'].'/runtime', $legacy.'/runtime');
        $safe = new SafePaths($legacy.'/runtime');
        $this->assertTrue($safe->delete($legacy.'/runtime/node_modules/axios')['ok']);
        $oldPeer = $legacy.'/runtime/node_modules/'.ReactFancyCandidate::NAME;
        $this->assertTrue($safe->delete($oldPeer)['ok']);
        $archive = new PharData($peer['tarball']);
        File::ensureDirectoryExists($oldPeer.'/dist');
        foreach (['package.json', 'dist/index.js'] as $file) {
            File::put($oldPeer.'/'.$file, $archive['package/'.$file]->getContent());
        }
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $lock = json_decode(file_get_contents($legacy.'/runtime/'.$file), true, flags: JSON_THROW_ON_ERROR);
            unset($lock['packages']['node_modules/axios'], $lock['packages']['node_modules/axios/node_modules/follow-redirects']);
            $lock['packages']['node_modules/'.ReactFancyCandidate::NAME] = ['version' => $peer['version'], 'integrity' => $peer['integrity']];
            File::put($legacy.'/runtime/'.$file, json_encode($lock));
        }
        $runtimeEntry = ['name' => $entry['name'], 'ecosystem' => 'npm', 'kind' => 'isolated-npm', 'commit' => $entry['commit'], 'path' => $legacy.'/runtime'];
        $before = (new FixtureCandidateHistory($legacy))->snapshot($runtimeEntry);
        $marker = json_encode(['peer' => $peer, 'source' => $source, 'runtime_sha256' => $before['sha256'], 'job_board' => $entry]);
        File::put($legacy.'/.peer-runtime.json', $marker);
        File::put($this->root.'/probe.mjs', 'import {who} from "@particle-academy/job-board"; process.stdout.write(who());');

        $this->assertSame('a|axios:locked|19.1.0|19.1.0', $this->boardProbe());
        $this->assertNotSame($legacy.'/runtime', $this->boardBase, 'The old valid fingerprint concealed its pruned graph; the new cache format must be selected.');
        $this->assertSame($before, (new FixtureCandidateHistory($legacy))->snapshot($runtimeEntry));
        $this->assertSame($marker, file_get_contents($legacy.'/.peer-runtime.json'));
    }

    #[DataProvider('unsupportedPeerEntries')]
    public function test_peer_archives_cannot_replace_unselected_packages(string $name): void
    {
        $entry = $this->boardRuntime(true);
        $history = new FixtureCandidateHistory($this->root.'/jobs/candidates');
        $before = $history->snapshot($entry);
        $state = file_get_contents(config('lab.certify.candidates'));
        $peer = $this->reactCandidate('a');
        $tar = $this->root.'/unsupported.tar';
        $archive = new PharData($tar);
        $archive->addFromString('package/package.json', json_encode(['name' => ReactFancyCandidate::NAME, 'version' => $peer['version']]));
        $archive->addFromString($name, 'unsupported');
        $archive->compress(Phar::GZ);
        unset($archive);
        $peer['tarball'] = $tar.'.gz';
        $peer['integrity'] = 'sha512-'.base64_encode(hash_file('sha512', $peer['tarball'], true));
        (new KitSiteHost)->saveCandidates(['react-fancy' => $peer]);

        try {
            (new FixtureRuntime)->npmBase('job-board');
            $this->fail('An unsupported packed entry was accepted.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Unsupported packed react-fancy entry', $error->getMessage());
        }
        $this->assertSame($before, $history->snapshot($entry));
        $this->assertSame($state, file_get_contents(config('lab.certify.candidates')));
    }

    public static function unsupportedPeerEntries(): array
    {
        return ['outside package' => ['outside.json'], 'bundled dependency' => ['package/node_modules/axios/index.js']];
    }

    public function test_matching_ledgers_do_not_hide_modified_installed_peer_bytes(): void
    {
        $peer = $this->reactCandidate('a');
        $dir = $this->root.'/tampered';
        File::ensureDirectoryExists($dir.'/node_modules/'.ReactFancyCandidate::NAME.'/dist');
        File::put($dir.'/node_modules/'.ReactFancyCandidate::NAME.'/package.json', json_encode(['name' => ReactFancyCandidate::NAME, 'version' => '6.29.0', 'type' => 'module', 'main' => 'dist/index.js']));
        File::put($dir.'/node_modules/'.ReactFancyCandidate::NAME.'/dist/index.js', 'export const candidate = "another-tree";');
        $lock = ['packages' => ['node_modules/'.ReactFancyCandidate::NAME => ['version' => '6.29.0', 'integrity' => $peer['integrity']]]];
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            File::put($dir.'/'.$file, json_encode($lock));
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('packed bytes');
        ReactFancyCandidate::verifyInstalled($dir, $peer);
    }

    public function test_a_shared_candidate_without_its_packed_selection_refuses(): void
    {
        $this->state(['react-fancy' => ['ecosystem' => 'npm', 'name' => ReactFancyCandidate::NAME, 'commit' => str_repeat('a', 40)]]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('--into=site-project');
        ReactFancyCandidate::selected();
    }

    public function test_an_unreadable_site_candidate_ledger_does_not_fall_back_to_a_release(): void
    {
        File::ensureDirectoryExists($this->root.'/kit');
        File::put($this->root.'/kit/candidates.json', '{broken ledger');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('site-project candidate state');
        ReactFancyCandidate::selected();
    }

    public function test_an_unreadable_writer_ledger_does_not_fall_back_to_packagist(): void
    {
        File::put(config('lab.certify.candidates'), '{broken ledger');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('candidate state');
        (new TemplateHost($this->root.'/host'))->candidates();
    }

    public function test_conflicting_candidate_commits_refuse_instead_of_choosing_a_release(): void
    {
        (new KitSiteHost)->saveCandidates(['react-fancy' => $this->reactCandidate('a')]);
        $this->state(['react-fancy' => ['ecosystem' => 'npm', 'name' => ReactFancyCandidate::NAME, 'commit' => str_repeat('b', 40)]]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('conflict');
        ReactFancyCandidate::selected();
    }

    public function test_a_changed_tarball_refuses_even_when_its_name_and_version_look_right(): void
    {
        $peer = $this->reactCandidate('a');
        (new KitSiteHost)->saveCandidates(['react-fancy' => $peer]);
        File::append($peer['tarball'], 'changed');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('integrity');
        ReactFancyCandidate::selected();
    }

    public function test_an_invalid_writer_candidate_does_not_silently_fall_back_to_packagist(): void
    {
        $this->state(['fine-print' => ['kind' => 'wrong', 'name' => 'particle-academy/fine-print']]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('release fallback refused');
        (new TemplateHost($this->root.'/host'))->candidates();
    }

    public static function cachedBrowsers(): array
    {
        return ['builder' => [BuilderFixture::class], 'chat' => [AgentChatFixture::class],
            'passkeys' => [PasskeysFixture::class], 'sign' => [SignFixture::class]];
    }

    #[DataProvider('cachedBrowsers')]
    public function test_cached_browser_fixtures_cannot_substitute_another_peer(string $fixtureClass): void
    {
        $peer = $this->reactCandidate('a');
        (new KitSiteHost)->saveCandidates(['react-fancy' => $peer]);
        $state = [];
        foreach (['fancy-template-ui', 'fancy-chat-ui', 'fancy-chat-js', 'fancy-passkeys-ui', 'fancy-sign-ui'] as $repo) {
            $state[$repo] = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => '@particle-academy/'.$repo,
                'tarball' => $peer['tarball'], 'integrity' => $peer['integrity'], 'commit' => str_repeat('c', 40)];
        }
        $this->state($state);
        $fixture = new $fixtureClass($this->root.'/cached');
        File::ensureDirectoryExists($fixture->dir());
        File::put($fixture->dir().'/.fixture.json', json_encode(['key' => $fixture->key(), 'react_fancy_candidate' => $this->reactCandidate('b')]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('selection');
        $fixture->ensure();
    }

    public static function browserAndNodeReferences(): array
    {
        return [
            'chat89' => [['slug' => 'agent-chat-laravel-v1', 'reference' => AgentChatRunner::REFERENCE, 'runner' => AgentChatRunner::class, 'kind' => AgentChatRunner::KIND]],
            'builder98' => [['slug' => 'template-builder-v1', 'reference' => TemplateBuilderRunner::REFERENCE, 'runner' => TemplateBuilderRunner::class, 'kind' => TemplateRunner::KIND]],
            'jobs105' => [['slug' => 'laravel-jobs-host-v1', 'reference' => LaravelJobsRunner::REFERENCE, 'runner' => LaravelJobsRunner::class, 'kind' => LaravelJobsRunner::KIND]],
        ];
    }

    #[DataProvider('browserAndNodeReferences')]
    public function test_the_job_persists_the_measured_peer_instead_of_later_shared_state(array $spec): void
    {
        $entry = $this->boardRuntime();
        $peer = $this->reactCandidate('a');
        (new KitSiteHost)->saveCandidates(['react-fancy' => $peer]);
        File::put($this->root.'/probe.mjs', 'import {who} from "@particle-academy/job-board"; process.stdout.write(who());');
        $this->assertSame('a', $this->boardProbe());
        $loaded = array_values(array_intersect($this->boardLoaded, [ReactFancyCandidate::NAME]));
        if ($spec['runner'] === LaravelJobsRunner::class) {
            $measured = ReactFancyCandidate::usage($this->boardBase, $loaded, ['job-board' => $entry], $peer);
        } else {
            $method = new \ReflectionMethod($spec['runner'], 'npmUsed');
            $measured = $method->invoke(new $spec['runner'], $this->boardBase, $loaded, $peer);
        }
        $this->assertSame(str_repeat('a', 40), $measured[0]['reference']);
        $persisted = $this->persist($spec, ['loaded_npm' => $loaded, 'used_packages' => $measured], function (): void {
            $this->state(['react-fancy' => ['ecosystem' => 'npm', 'name' => ReactFancyCandidate::NAME, 'commit' => str_repeat('b', 40)]]);
        });
        $this->assertSame($measured, $persisted);
    }

    public static function templateReferences(): array
    {
        return [
            'quote96' => [['slug' => 'template-quote-v1', 'reference' => TemplateRunner::REFERENCE, 'runner' => TemplateRunner::class, 'kind' => TemplateRunner::KIND]],
            'builder98' => [['slug' => 'template-builder-v1', 'reference' => TemplateBuilderRunner::REFERENCE, 'runner' => TemplateBuilderRunner::class, 'kind' => TemplateRunner::KIND]],
        ];
    }

    #[DataProvider('templateReferences')]
    public function test_real_composer_path_installs_and_loaded_classes_persist_the_writer_candidate(array $spec): void
    {
        // Tiny controlled packages exercise transport and provenance, not the
        // benchmark's rendering checks. Composer installs them without network.
        $writer = $this->writer('a');
        File::ensureDirectoryExists($writer['path'].'/src');
        File::put($writer['path'].'/composer.json', json_encode(['name' => $writer['name'], 'version' => '0.8.0',
            'autoload' => ['psr-4' => ['PeerWriter\\' => 'src/']]]));
        File::put($writer['path'].'/src/Writer.php', '<?php namespace PeerWriter; final class Writer { public static function render(): string { return "candidate-a"; } }');
        $template = $this->root.'/template';
        File::ensureDirectoryExists($template.'/src');
        File::put($template.'/composer.json', json_encode(['name' => 'particle-academy/fancy-template', 'version' => '0.5.0',
            'require' => ['particle-academy/fine-print' => '^0.8'], 'autoload' => ['psr-4' => ['PeerTemplate\\' => 'src/']]]));
        File::put($template.'/src/Quote.php', '<?php namespace PeerTemplate; final class Quote { public static function render(): string { return \PeerWriter\Writer::render(); } }');
        $this->state(['fine-print' => $writer, 'fancy-template' => ['kind' => 'host-path', 'ecosystem' => 'packagist',
            'name' => 'particle-academy/fancy-template', 'path' => $template, 'commit' => str_repeat('c', 40), 'version' => '0.5.0']]);
        $prior = [];
        foreach (['COMPOSER_DISABLE_NETWORK' => '1', 'COMPOSER_NO_AUDIT' => '1'] as $name => $value) {
            $prior[$name] = [getenv($name), $_ENV[$name] ?? null];
            putenv($name.'='.$value);
            $_ENV[$name] = $value;
        }
        try {
            $host = (new TemplateHost($this->root.'/host'))->ensure();
        } finally {
            foreach ($prior as $name => [$value, $env]) {
                putenv($value === false ? $name : $name.'='.$value);
                if ($env === null) {
                    unset($_ENV[$name]);
                } else {
                    $_ENV[$name] = $env;
                }
            }
        }
        File::put($this->root.'/probe.php', '<?php require $argv[1]."/vendor/autoload.php"; echo \PeerTemplate\Quote::render();');
        $log = $this->root.'/classes.log';
        $process = new Process([(string) config('lab.kit_site.php'), '-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php'), $this->root.'/probe.php', $host['dir']],
            env: ['LAB_CLASS_LOG' => $log, 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($host['dir']))]);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('candidate-a', $process->getOutput());
        $loaded = LoadedClasses::packages($host['dir'], $log)['loaded'];
        $this->assertContains('particle-academy/fine-print', $loaded);
        $measured = UsedPackages::projectUsage($host['dir'], $loaded)['used'];
        $this->assertSame(str_repeat('a', 40), array_column($measured, 'reference', 'repo')['fine-print']);
        $persisted = $this->persist($spec, ['project_dir' => $host['dir'], 'loaded' => $loaded]);
        $this->assertSame($measured, $persisted);
    }

    private function persist(array $spec, array $detail, ?\Closure $afterMeasurement = null): array
    {
        $tests = new LabTests;
        $row = $tests->findBySlug($spec['slug']);
        if ($row['status'] !== 'approved') {
            $row = $tests->approveAsAgent($row['id'], 'unit-test', 'controlled peer transport/provenance regression');
        }
        $lanes = (new TestLanes)->replace($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => $spec['reference']]]);
        $run = (new LabRuns)->runLane($lanes[0]['id'], reviewPolicy: 'checks');
        $id = $run['lanes'][0]['id'];
        $report = new KitSiteReport(LabTest::fromRow($row), Verdict::pass('Controlled provenance fixture, not a benchmark certification.'), $detail,
            ['instrument' => $spec['kind']], $spec['kind']);
        $this->mock($spec['runner'], static function ($mock) use ($report, $afterMeasurement): void {
            $mock->shouldReceive('run')->once()->andReturnUsing(static function () use ($report, $afterMeasurement): KitSiteReport {
                $afterMeasurement?->__invoke();

                return $report;
            });
        });
        (new RunLaneJob($id))->handle();
        $lane = DB::table('lab_lanes')->find($id);
        $this->assertSame('clean', $lane->status, (string) $lane->error);

        return json_decode($lane->used, true, flags: JSON_THROW_ON_ERROR);
    }

    private function boardProbe(): string
    {
        $this->boardBase = (new FixtureRuntime)->npmBase('job-board');
        $coverage = $this->root.'/coverage-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($coverage);
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/node/fixture-entry.mjs'), $this->boardBase, $this->root.'/probe.mjs'], env: ['NODE_V8_COVERAGE' => $coverage]);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $convert = new Process([(string) config('lab.lanes.node'), base_path('lanes/sidecar/node/coverage.mjs'), $coverage, $coverage.'/mapped.json', $this->boardBase]);
        $convert->run();
        $this->assertSame(0, $convert->getExitCode(), $convert->getErrorOutput());
        $this->boardLoaded = json_decode((string) file_get_contents($coverage.'/mapped.json'), true)['packages'];

        return $process->getOutput();
    }

    private function boardRuntime(bool $withResolvedPeers = false): array
    {
        config(['lab.laravel_jobs.root' => $this->root.'/jobs']);
        $dir = $this->root.'/jobs/candidates/install-control';
        $runtime = $dir.'/runtime';
        $board = ['name' => '@particle-academy/job-board', 'version' => '0.3.0', 'type' => 'module', 'main' => 'index.js'];
        $react = ['name' => '@particle-academy/react-fancy', 'version' => '6.29.0', 'type' => 'module', 'main' => 'index.js'];
        $source = 'import {candidate} from "@particle-academy/react-fancy"; export const who = () => candidate();';
        $resolved = [];
        if ($withResolvedPeers) {
            $board['peerDependencies'] = ['axios' => '>=1', 'react' => '^19', 'react-dom' => '^19', ReactFancyCandidate::NAME => '>=4'];
            $source = 'import {candidate} from "@particle-academy/react-fancy"; import axios from "axios"; import {version as reactVersion} from "react"; import {version as domVersion} from "react-dom"; export const who = () => candidate()+"|"+axios()+"|"+reactVersion+"|"+domVersion;';
            $resolved = [
                'axios' => [['name' => 'axios', 'version' => '1.9.9', 'dependencies' => ['follow-redirects' => '1.0.0']], 'import {resolved} from "follow-redirects"; export default function axios() { return "axios:"+resolved(); }'],
                'axios/node_modules/follow-redirects' => [['name' => 'follow-redirects', 'version' => '1.0.0'], 'export function resolved() { return "locked"; }'],
                'react' => [['name' => 'react', 'version' => '19.1.0'], 'export const version = "19.1.0";'],
                'react-dom' => [['name' => 'react-dom', 'version' => '19.1.0'], 'export const version = "19.1.0";'],
                ReactFancyCandidate::NAME.'/node_modules/retained-math' => [['name' => 'retained-math', 'version' => '1.0.0'], 'export const preserved = true;'],
            ];
            foreach ($resolved as $package => [$manifest, $code]) {
                File::ensureDirectoryExists($runtime.'/node_modules/'.$package);
                File::put($runtime.'/node_modules/'.$package.'/package.json', json_encode($manifest + ['type' => 'module', 'main' => 'index.js']));
                File::put($runtime.'/node_modules/'.$package.'/index.js', $code);
            }
            File::ensureDirectoryExists($runtime.'/node_modules/axios/.retained');
            File::put($runtime.'/node_modules/axios/.retained/canary', 'preserved hidden cache');
        }
        File::ensureDirectoryExists($runtime.'/node_modules/'.$board['name']);
        File::ensureDirectoryExists($runtime.'/node_modules/'.$react['name']);
        File::put($runtime.'/node_modules/'.$board['name'].'/package.json', json_encode($board));
        File::put($runtime.'/node_modules/'.$board['name'].'/index.js', $source);
        File::put($runtime.'/node_modules/'.$react['name'].'/package.json', json_encode($react));
        File::put($runtime.'/node_modules/'.$react['name'].'/index.js', 'export function candidate() { return "release"; }');
        $tar = $dir.'/board.tar';
        $archive = new PharData($tar);
        $archive->addFromString('package/package.json', json_encode($board));
        $archive->addFromString('package/index.js', $source);
        $archive->compress(Phar::GZ);
        unset($archive);
        $packed = $tar.'.gz';
        $integrity = 'sha512-'.base64_encode(hash_file('sha512', $packed, true));
        $dependencies = [$board['name'] => 'file:'.str_replace('\\', '/', $packed), $react['name'] => $react['version']];
        File::put($runtime.'/package.json', json_encode(['name' => 'control-runtime', 'private' => true, 'type' => 'module', 'dependencies' => $dependencies]));
        $packages = ['' => ['name' => 'control-runtime', 'dependencies' => $dependencies],
            'node_modules/'.$board['name'] => ['version' => $board['version'], 'resolved' => $dependencies[$board['name']], 'integrity' => $integrity],
            'node_modules/'.$react['name'] => ['version' => $react['version']]];
        foreach ($resolved as $package => [$manifest]) {
            $packages['node_modules/'.$package] = ['version' => $manifest['version'], 'resolved' => 'https://unit.invalid/'.$manifest['name'].'-'.$manifest['version'].'.tgz', 'peer' => true] + array_intersect_key($manifest, ['dependencies' => true]);
        }
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            File::put($runtime.'/'.$file, json_encode(['name' => 'control-runtime', 'lockfileVersion' => 3, 'requires' => true, 'packages' => $packages]));
        }
        $entry = ['name' => $board['name'], 'version' => $board['version'], 'ecosystem' => 'npm', 'kind' => 'isolated-npm',
            'commit' => str_repeat('c', 40), 'path' => $dir, 'tarball' => $packed, 'integrity' => $integrity];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/jobs/candidates'))->snapshot($entry);
        $this->state(['job-board' => $entry]);

        return $entry;
    }

    private function assertReactCandidateChangesKey(BuilderFixture|AgentChatFixture|PasskeysFixture|SignFixture $fixture): void
    {
        $release = $fixture->key();
        $first = $this->reactCandidate('a');
        (new KitSiteHost)->saveCandidates(['react-fancy' => $first]);
        $selected = $fixture->key();
        $this->assertNotSame($release, $selected, 'A release fixture must not hide an installed candidate.');
        (new KitSiteHost)->saveCandidates(['react-fancy' => $this->reactCandidate('b')]);
        $this->assertNotSame($selected, $fixture->key());
        (new KitSiteHost)->saveCandidates(['react-fancy' => $first]);
        $this->assertSame($selected, $fixture->key());
        (new KitSiteHost)->saveCandidates([]);
        $this->assertSame($release, $fixture->key());
    }

    private function writer(string $commit): array
    {
        File::ensureDirectoryExists($this->root.'/writer');
        File::put($this->root.'/writer/composer.json', json_encode(['name' => 'particle-academy/fine-print', 'version' => '0.8.0']));

        return ['kind' => 'host-path', 'ecosystem' => 'packagist', 'name' => 'particle-academy/fine-print',
            'path' => $this->root.'/writer', 'version' => '0.8.0', 'commit' => str_repeat($commit, 40)];
    }

    private function reactCandidate(string $commit): array
    {
        $tar = $this->root.'/react-'.$commit.'.tar';
        $archive = new PharData($tar);
        $archive->addFromString('package/package.json', json_encode(['name' => '@particle-academy/react-fancy', 'version' => '6.29.0', 'type' => 'module', 'main' => 'dist/index.js']));
        $archive->addFromString('package/dist/index.js', 'export function candidate() { return "'.$commit.'"; }');
        $archive->compress(Phar::GZ);
        unset($archive);
        $packed = $tar.'.gz';

        return ['name' => '@particle-academy/react-fancy', 'commit' => str_repeat($commit, 40), 'tarball' => $packed,
            'integrity' => 'sha512-'.base64_encode(hash_file('sha512', $packed, true)), 'version' => '6.29.0'];
    }

    private function state(array $state): void
    {
        File::put(config('lab.certify.candidates'), json_encode($state));
    }
}
