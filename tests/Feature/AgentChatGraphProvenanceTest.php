<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\AgentChat\AgentChatGraphCandidate;
use App\Lab\AgentChat\AgentChatGraphProvenance;
use App\Lab\AgentChat\AgentChatHost;
use App\Lab\Certify\FixtureCandidateHistory;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class AgentChatGraphProvenanceTest extends TestCase
{
    private string $root;

    private array $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/graph-proof-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root.'/vendor/'.AgentChatGraphCandidate::NAME.'/src/Storage');
        File::ensureDirectoryExists($this->root.'/vendor/composer');
        File::put($this->root.'/vendor/'.AgentChatGraphCandidate::NAME.'/composer.json', '{"name":"particle-academy/prism-graph"}');
        File::put($this->root.'/vendor/'.AgentChatGraphCandidate::NAME.'/src/Storage/PdoGraphStore.php', '<?php // selected fixture');
        $this->entry = ['name' => AgentChatGraphCandidate::NAME, 'version' => '0.4.0', 'commit' => str_repeat('b', 40),
            'path' => '/fixture/selected-graph', 'files' => AdvisorProvenance::files($this->root.'/vendor/'.AgentChatGraphCandidate::NAME)];
        $package = ['name' => $this->entry['name'], 'version' => '0.4.0',
            'dist' => ['type' => 'path', 'url' => $this->entry['path'], 'reference' => $this->entry['commit']]];
        File::put($this->root.'/composer.lock', json_encode(['packages' => [$package]], JSON_THROW_ON_ERROR));
        File::put($this->root.'/vendor/composer/installed.json', json_encode(['packages' => [$package]], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_lock_installed_metadata_and_every_selected_byte_agree(): void
    {
        $this->assertSame($this->entry['commit'], AgentChatGraphProvenance::installed($this->root, $this->entry)['commit']);
    }

    #[DataProvider('substitutions')]
    public function test_released_substitutions_or_tampered_files_refuse(string $fault): void
    {
        if ($fault === 'code') {
            File::append($this->root.'/vendor/'.AgentChatGraphCandidate::NAME.'/src/Storage/PdoGraphStore.php', '// released');
        } else {
            $file = $this->root.($fault === 'lock' ? '/composer.lock' : '/vendor/composer/installed.json');
            $data = json_decode(File::get($file), true, flags: JSON_THROW_ON_ERROR);
            $data['packages'][0]['dist']['reference'] = str_repeat('c', 40);
            File::put($file, json_encode($data, JSON_THROW_ON_ERROR));
        }
        $this->expectException(RuntimeException::class);
        AgentChatGraphProvenance::installed($this->root, $this->entry);
    }

    public static function substitutions(): array
    {
        return [['lock'], ['installed'], ['code']];
    }

    public function test_only_real_selected_store_operations_earn_credit(): void
    {
        $file = $this->profile();
        $proof = AgentChatGraphProvenance::execution($this->root, $file, $this->entry, $this->limits());
        $this->assertSame($this->entry['commit'], $proof['commit']);
        $this->assertSame(['facts', 'listSources', 'storeSource', 'textSearch'], array_keys($proof['operations']));
        $this->assertSame(['src/Storage/PdoGraphStore.php'], array_keys($proof['files']));
        $this->assertStringNotContainsString($this->root, json_encode($proof, JSON_THROW_ON_ERROR));
    }

    public function test_a_loaded_class_without_executed_store_operations_earns_nothing(): void
    {
        $file = $this->profile(['__construct']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('operations');
        AgentChatGraphProvenance::execution($this->root, $file, $this->entry, $this->limits());
    }

    public function test_a_profile_from_another_copy_is_not_selected_execution(): void
    {
        $file = $this->profile();
        $raw = File::get($file);
        File::put($file, str_replace(str_replace('\\', '/', $this->root).'/vendor/', '/fixture/released/vendor/', $raw));
        $this->expectException(RuntimeException::class);
        AgentChatGraphProvenance::execution($this->root, $file, $this->entry, $this->limits());
    }

    public function test_an_over_limit_profile_is_refused_instead_of_truncated(): void
    {
        $file = $this->profile();
        $this->expectException(RuntimeException::class);
        AgentChatGraphProvenance::execution($this->root, $file, $this->entry, ['bytes' => 1, 'events' => 10]);
    }

    public function test_a_cached_host_rechecks_the_base_lock_and_derived_lock_difference(): void
    {
        $info = $this->marker();
        AgentChatGraphProvenance::host($this->root, $info, $this->entry);
        $this->assertTrue(true);
        File::append($this->root.'/graph-base.lock', ' ');
        $this->expectException(RuntimeException::class);
        AgentChatGraphProvenance::host($this->root, $info, $this->entry);
    }

    public function test_a_cached_host_cannot_claim_an_unrelated_lock_update(): void
    {
        $info = $this->marker();
        $lock = json_decode(File::get($this->root.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        $lock['packages'][] = ['name' => 'fixture/unrelated', 'version' => '1.0.0'];
        File::put($this->root.'/composer.lock', json_encode($lock, JSON_THROW_ON_ERROR));
        $info['graph_host_sha256']['composer.lock'] = hash_file('sha256', $this->root.'/composer.lock');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unrelated');
        AgentChatGraphProvenance::host($this->root, $info, $this->entry);
    }

    public function test_a_cached_host_cannot_restore_the_released_provider_list(): void
    {
        $info = $this->marker();
        File::ensureDirectoryExists($this->root.'/bootstrap/cache');
        File::put($this->root.'/bootstrap/cache/packages.php', '<?php return ["released-provider" => []];');
        $this->expectException(RuntimeException::class);
        AgentChatGraphProvenance::host($this->root, $info, $this->entry);
    }

    public function test_settlement_rechecks_selected_execution_and_preserves_other_earned_packages(): void
    {
        [$summary, $used] = $this->runReceipt();
        $this->assertSame($used, AgentChatGraphProvenance::verifyReceipt($summary, $used));
        File::append($summary['run_dir'].'/graph-execution.ndjson', '{}'."\n");
        $this->expectException(RuntimeException::class);
        AgentChatGraphProvenance::verifyReceipt($summary, $used);
    }

    public function test_a_receipt_naming_the_released_commit_cannot_earn_selected_credit(): void
    {
        [$summary, $used] = $this->runReceipt();
        $used[0]['reference'] = str_repeat('c', 40);
        $this->expectException(RuntimeException::class);
        AgentChatGraphProvenance::verifyReceipt($summary, $used);
    }

    public function test_removing_a_selection_before_settlement_refuses_instead_of_falling_back(): void
    {
        [$summary, $used] = $this->runReceipt();
        File::put($this->root.'/state.json', '{}');
        $this->expectException(RuntimeException::class);
        AgentChatGraphProvenance::verifyReceipt($summary, $used);
    }

    public function test_without_a_selection_existing_plain_usage_is_unchanged(): void
    {
        config(['lab.certify.candidates' => $this->root.'/absent.json']);
        $used = [['name' => 'particle-academy/prism-graph', 'reference' => str_repeat('c', 40)]];
        $this->assertSame($used, AgentChatGraphProvenance::verifyReceipt([], $used));
    }

    #[DataProvider('partialReceipts')]
    public function test_partial_selected_receipts_cannot_turn_into_plain_credit(string $field): void
    {
        config(['lab.certify.candidates' => $this->root.'/absent.json']);
        $this->expectException(RuntimeException::class);
        AgentChatGraphProvenance::verifyReceipt([$field => []], []);
    }

    public static function partialReceipts(): array
    {
        return [['graph_candidate'], ['graph_provenance']];
    }

    public function test_the_selected_manifest_replaces_the_released_provider_discovery_cache(): void
    {
        $file = $this->root.'/vendor/'.AgentChatGraphCandidate::NAME.'/composer.json';
        $manifest = ['name' => AgentChatGraphCandidate::NAME, 'extra' => ['laravel' => ['providers' => ['FixtureGraph\\SelectedProvider']]]];
        File::put($file, json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->entry['files'] = AdvisorProvenance::files(dirname($file));
        $installed = json_decode(File::get($this->root.'/vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
        $installed['packages'][0]['extra'] = $manifest['extra'];
        File::put($this->root.'/vendor/composer/installed.json', json_encode($installed, JSON_THROW_ON_ERROR));
        File::ensureDirectoryExists($this->root.'/bootstrap/cache');
        File::put($this->root.'/composer.json', '{}');
        File::put($this->root.'/bootstrap/cache/packages.php', '<?php return ["old" => ["providers" => ["FixtureGraph\\\\ReleasedProvider"]]];');
        File::put($this->root.'/bootstrap/cache/services.php', '<?php return ["stale" => true];');
        $autoload = var_export(base_path('vendor/autoload.php'), true);
        File::put($this->root.'/artisan', '<?php require '.$autoload.'; if (($argv[1] ?? "") !== "package:discover") exit(3);'
            .'(new Illuminate\\Foundation\\PackageManifest(new Illuminate\\Filesystem\\Filesystem, __DIR__, __DIR__."/bootstrap/cache/packages.php"))->build();');
        $called = false;
        AgentChatGraphCandidate::rediscover($this->root, $this->entry, function (string $label, array $command) use (&$called): void {
            $called = true;
            $this->assertSame('graph package discovery', $label);
            $this->assertFileDoesNotExist($this->root.'/bootstrap/cache/packages.php', 'Stale provider classes must not boot before discovery.');
            $this->assertFileDoesNotExist($this->root.'/bootstrap/cache/services.php');
            $process = new Process($command, $this->root);
            $process->run();
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        });
        $this->assertTrue($called);
        $cache = require $this->root.'/bootstrap/cache/packages.php';
        $this->assertSame(['FixtureGraph\\SelectedProvider'], $cache[AgentChatGraphCandidate::NAME]['providers']);
        $this->assertStringNotContainsString('ReleasedProvider', File::get($this->root.'/bootstrap/cache/packages.php'));
    }

    private function runReceipt(): array
    {
        $path = $this->root.'/candidates/source';
        File::copyDirectory($this->root.'/vendor/'.AgentChatGraphCandidate::NAME, $path);
        $entry = ['ecosystem' => 'packagist', 'kind' => 'host-path', 'name' => AgentChatGraphCandidate::NAME,
            'version' => '0.4.0', 'commit' => str_repeat('b', 40), 'path' => $path];
        config(['lab.agent_chat.root' => $this->root, 'lab.certify.candidates' => $this->root.'/state.json',
            'lab.agent_chat.graph_execution' => $this->limits()]);
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($entry);
        File::put($this->root.'/state.json', json_encode(['prism-graph' => $entry], JSON_THROW_ON_ERROR));
        $this->entry = AgentChatGraphCandidate::selected();
        foreach (['composer.lock', 'vendor/composer/installed.json'] as $file) {
            $data = json_decode(File::get($this->root.'/'.$file), true, flags: JSON_THROW_ON_ERROR);
            $data['packages'][0]['dist']['url'] = $path;
            File::put($this->root.'/'.$file, json_encode($data, JSON_THROW_ON_ERROR));
        }
        File::put($this->root.'/'.AgentChatHost::MARKER, json_encode($this->marker(), JSON_THROW_ON_ERROR));
        File::ensureDirectoryExists($this->root.'/run');
        File::copy($this->profile(), $this->root.'/run/graph-execution.ndjson');
        $proof = AgentChatGraphProvenance::execution($this->root, $this->root.'/run/graph-execution.ndjson', $this->entry, $this->limits());
        $used = [['repo' => 'prism-graph', 'name' => AgentChatGraphCandidate::NAME, 'ecosystem' => 'packagist', 'version' => '0.4.0', 'reference' => $entry['commit']],
            ['repo' => 'fancy-chat-php', 'name' => 'particle-academy/fancy-chat-php', 'ecosystem' => 'packagist', 'version' => '0.6.0', 'reference' => str_repeat('a', 40)]];

        return [['project_dir' => $this->root, 'run_dir' => $this->root.'/run',
            'graph_candidate' => AgentChatGraphCandidate::fingerprint($this->entry), 'graph_provenance' => $proof], $used];
    }

    private function marker(): array
    {
        File::put($this->root.'/composer.json', '{"require":{"particle-academy/prism-graph":"^0.4"}}');
        $after = json_decode(File::get($this->root.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        $before = $after;
        $before['packages'][0]['dist'] = ['type' => 'zip', 'url' => 'https://example.com/graph.zip'];
        File::put($this->root.'/graph-base.lock', json_encode($before, JSON_THROW_ON_ERROR));
        File::put($this->root.'/graph-lock-difference.json', json_encode(AgentChatGraphCandidate::lockDifference($before, $after), JSON_THROW_ON_ERROR));
        File::ensureDirectoryExists($this->root.'/bootstrap/cache');
        File::put($this->root.'/bootstrap/cache/packages.php', '<?php return [];');
        $hashes = [];
        foreach (['composer.json', 'composer.lock', 'graph-base.lock', 'graph-lock-difference.json', 'bootstrap/cache/packages.php'] as $file) {
            $hashes[$file] = hash_file('sha256', $this->root.'/'.$file);
        }

        return ['graph_candidate' => $this->entry, 'graph_host_sha256' => $hashes,
            'graph_lock_difference' => AgentChatGraphCandidate::lockDifference($before, $after)];
    }

    private function limits(): array
    {
        return ['bytes' => 100000, 'events' => 100];
    }

    private function profile(array $methods = ['storeSource', 'listSources', 'textSearch', 'facts']): string
    {
        $file = $this->root.'/graph-execution.ndjson';
        $source = $this->root.'/vendor/'.AgentChatGraphCandidate::NAME.'/src/Storage/PdoGraphStore.php';
        $events = array_map(static fn (string $method): string => json_encode(['class' => 'Prism\\Graph\\Storage\\PdoGraphStore',
            'method' => $method, 'file' => str_replace('\\', '/', $source), 'sha256' => hash_file('sha256', $source)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $methods);
        File::put($file, implode("\n", $events)."\n");

        return $file;
    }
}
