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
