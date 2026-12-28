<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\AgentChat\AgentChatGraphCandidate;
use App\Lab\AgentChat\AgentChatHost;
use App\Lab\AgentChat\AgentChatPackages;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Records\CliSurfaces;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

final class AgentChatGraphCandidateTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/agent-graph-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root);
        config(['lab.agent_chat.root' => $this->root, 'lab.certify.candidates' => $this->root.'/state.json',
            'lab.kit_site.root' => $this->root.'/kit', 'lab.kit_site.starter' => base_path()]);
        File::put($this->root.'/state.json', '{}');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_the_knowledge_package_has_an_optional_retained_candidate_route(): void
    {
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/prism-graph', 'repo' => 'prism-graph'], (new CandidateInstaller)->resolve('prism-graph'));
        $this->assertNotContains('prism-graph', AgentChatPackages::hostRepos(), 'The graph must not become a mandatory selection.');
    }

    public function test_a_graph_selection_changes_the_host_key_and_the_measured_candidate_record(): void
    {
        $host = new AgentChatHost;
        $plain = $host->key();
        $entry = $this->select();
        $this->assertNotSame($plain, $host->key(), 'The selected graph must not reuse the released host.');
        $record = $host->labCandidatesRecord()['prism-graph'] ?? null;
        $this->assertIsArray($record);
        $this->assertSame($entry['commit'], $record['commit']);
        $this->assertSame($entry['path'], $record['path']);
    }

    public function test_changed_selected_graph_source_refuses_instead_of_using_packagist(): void
    {
        $entry = $this->select();
        File::append($entry['path'].'/src/Graph.php', '// changed source');
        $this->expectException(RuntimeException::class);
        (new AgentChatHost)->labCandidatesRecord();
    }

    public function test_plain_host_keeps_its_range_and_does_not_require_a_graph_selection(): void
    {
        $this->assertSame([], (new AgentChatHost)->labCandidatesRecord());
        $this->assertSame(['particle-academy/prism-graph' => '^0.4'], AgentChatHost::REQUIRE);
        $this->assertSame(['fancy-chat-php'], AgentChatPackages::hostRepos());
    }

    public function test_the_graph_repository_keeps_the_package_constraints_and_exact_reference(): void
    {
        $entry = $this->select();
        $manifest = json_decode(File::get($entry['path'].'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $manifest['require'] = ['php' => '^8.4', 'fixture/existing-peer' => '^1.0'];
        File::put($entry['path'].'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $before = File::get($entry['path'].'/composer.json');
        $repository = AgentChatGraphCandidate::repository($entry);
        $this->assertSame('package', $repository['type']);
        $this->assertSame($manifest['require'], $repository['package']['require']);
        $this->assertSame(['type' => 'path', 'url' => $entry['path'], 'reference' => $entry['commit']], $repository['package']['dist']);
        $this->assertFalse($repository['package']['transport-options']['symlink']);
        $this->assertSame($before, File::get($entry['path'].'/composer.json'));
    }

    public function test_graph_lock_proofs_are_classified_as_local_host_artifacts(): void
    {
        foreach (['graph-base.lock', 'graph-lock-difference.json'] as $file) {
            $this->assertNotNull(CliSurfaces::classify('agent-chat-host', 'hosts/fixture/'.$file));
        }
    }

    public function test_unversioned_graph_source_uses_only_an_explicit_composer_alias(): void
    {
        $entry = $this->select();
        $entry['version'] = null;
        $entry['as'] = '0.4.0';
        $manifest = json_decode(File::get($entry['path'].'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($manifest['version']);
        File::put($entry['path'].'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($entry);
        File::put($this->root.'/state.json', json_encode(['prism-graph' => $entry], JSON_THROW_ON_ERROR));
        $this->assertSame('0.4.0', AgentChatGraphCandidate::selected()['version']);
        unset($entry['as']);
        File::put($this->root.'/state.json', json_encode(['prism-graph' => $entry], JSON_THROW_ON_ERROR));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('--as');
        AgentChatGraphCandidate::selected();
    }

    public function test_a_bad_cached_host_names_its_folder_and_the_rebuild_action(): void
    {
        $this->select();
        $state = json_decode(File::get($this->root.'/state.json'), true, flags: JSON_THROW_ON_ERROR);
        $state['fancy-chat-php'] = ['kind' => 'host-path', 'name' => 'particle-academy/fancy-chat-php', 'path' => '/fixture/chat', 'commit' => str_repeat('a', 40)];
        File::put($this->root.'/state.json', json_encode($state, JSON_THROW_ON_ERROR));
        $host = new AgentChatHost;
        $dir = $host->dir();
        File::ensureDirectoryExists($dir);
        File::put($dir.'/'.AgentChatHost::MARKER, '{}');
        try {
            $host->ensure();
            $this->fail('A stale selected host was accepted.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString($dir, $error->getMessage());
            $this->assertStringContainsString('Remove this host folder and run again', $error->getMessage());
            $this->assertFileExists($dir.'/'.AgentChatHost::MARKER, 'A refusal must not silently remove evidence.');
        }
    }

    public function test_repository_metadata_with_shell_characters_is_written_as_data_with_constraints_intact(): void
    {
        $entry = $this->select();
        $manifest = json_decode(File::get($entry['path'].'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $manifest['require-dev'] = ['fixture/testbench' => '^10.0 || ^11.0'];
        $manifest['description'] = 'fixture & echo forbidden > canary.txt | fixture';
        File::put($entry['path'].'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $host = $this->root.'/host';
        File::ensureDirectoryExists($host);
        $original = ['require' => AgentChatHost::REQUIRE, 'repositories' => [['type' => 'composer', 'url' => 'https://example.com/packages'], ['packagist.org' => false]]];
        File::put($host.'/composer.json', json_encode($original, JSON_THROW_ON_ERROR));
        AgentChatGraphCandidate::configure($host, $entry);
        $configured = json_decode(File::get($host.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($original['require'], $configured['require']);
        $this->assertTrue(array_is_list($configured['repositories']));
        $this->assertSame($original['repositories'], array_slice($configured['repositories'], 1));
        $this->assertSame(AgentChatGraphCandidate::repository($entry), $configured['repositories'][0]);
        $this->assertSame('^10.0 || ^11.0', $configured['repositories'][0]['package']['require-dev']['fixture/testbench']);
        $this->assertSame($manifest['description'], $configured['repositories'][0]['package']['description']);
        $this->assertFileDoesNotExist($host.'/canary.txt');
    }

    private function select(): array
    {
        $path = $this->root.'/candidates/graph';
        File::ensureDirectoryExists($path.'/src');
        File::put($path.'/composer.json', json_encode(['name' => 'particle-academy/prism-graph', 'version' => '0.4.0',
            'autoload' => ['psr-4' => ['Prism\\Graph\\' => 'src/']]], JSON_THROW_ON_ERROR));
        File::put($path.'/src/Graph.php', '<?php namespace Prism\\Graph; final class Graph {}');
        $entry = ['ecosystem' => 'packagist', 'kind' => 'host-path', 'name' => 'particle-academy/prism-graph',
            'commit' => str_repeat('b', 40), 'version' => '0.4.0', 'path' => $path];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($entry);
        File::put($this->root.'/state.json', json_encode(['prism-graph' => $entry], JSON_THROW_ON_ERROR));

        return $entry;
    }
}
