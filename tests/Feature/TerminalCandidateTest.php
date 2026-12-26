<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Terminal\TerminalCandidates;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class TerminalCandidateTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/terminal-candidates-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root);
        config(['lab.terminal.root' => $this->root, 'lab.certify.candidates' => $this->root.'/registry.json']);
    }

    protected function tearDown(): void
    {
        $real = realpath($this->root);
        $parent = realpath(storage_path('framework/testing'));
        $this->assertNotFalse($real);
        $this->assertTrue(str_starts_with($real, $parent.DIRECTORY_SEPARATOR));
        $this->assertFalse(is_link($this->root));
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_only_the_named_root_is_selected_and_stale_unselected_candidates_do_not_block_it(): void
    {
        $pty = $this->candidate('fancy-pty', '0.5.1');
        File::put($this->root.'/registry.json', json_encode(['fancy-pty' => $pty,
            'fancy-term-host' => ['commit' => 'stale'], 'another-repo' => ['path' => 'not-readable']]));
        $before = File::get($this->root.'/registry.json');
        $selection = (new TerminalCandidates)->selected('pty');
        $this->assertSame(['pty'], array_keys($selection));
        $this->assertSame($pty['commit'], $selection['pty']['commit']);
        $this->assertSame(hash('sha256', 'exports.open = () => "real";'), $selection['pty']['files']['dist/index.cjs']);
        $this->assertSame($before, File::get($this->root.'/registry.json'));
    }

    public function test_explicit_related_roots_are_both_verified_without_changing_either_artifact(): void
    {
        $state = ['fancy-term-host' => $this->candidate('fancy-term-host', '0.13.1'),
            'fancy-pty' => $this->candidate('fancy-pty', '0.5.1')];
        File::put($this->root.'/registry.json', json_encode($state));
        $before = array_map(fn ($entry) => hash_file('sha256', $entry['tarball']), $state);
        $selection = (new TerminalCandidates)->selected('host', ['fancy-term-host', 'fancy-pty']);
        $this->assertSame(['host', 'pty'], array_keys($selection));
        $this->assertSame($before, array_map(fn ($entry) => hash_file('sha256', $entry['tarball']), $state));
    }

    public function test_a_missing_required_root_or_unrelated_selection_refuses(): void
    {
        File::put($this->root.'/registry.json', json_encode(['fancy-pty' => $this->candidate('fancy-pty', '0.5.1')]));
        foreach ([['host', []], ['host', ['fancy-pty']], ['pty', ['unrelated']], ['unknown', []]] as [$focus, $selected]) {
            try {
                (new TerminalCandidates)->selected($focus, $selected);
                $this->fail('An incomplete or unrelated terminal selection was admitted.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('terminal', strtolower($error->getMessage()));
            }
        }
    }

    public function test_an_artifact_without_its_retained_snapshot_or_with_changed_bytes_refuses(): void
    {
        $entry = $this->candidate('fancy-pty', '0.5.1');
        $missing = $entry;
        unset($missing['artifact']);
        foreach ([$missing, array_replace($entry, ['integrity' => 'sha512-not-this-artifact'])] as $changed) {
            File::put($this->root.'/registry.json', json_encode(['fancy-pty' => $changed]));
            try {
                (new TerminalCandidates)->selected('pty');
                $this->fail('Unverifiable terminal bytes were admitted.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('terminal', strtolower($error->getMessage()));
            }
        }
    }

    public function test_a_declared_entry_missing_from_the_selected_pack_refuses_before_installation(): void
    {
        $tarball = $this->root.'/missing-entry.tgz';
        $pack = NpmPackFixture::make($tarball, '@particle-academy/fancy-pty', '0.5.1', [], ['main' => 'dist/index.cjs']);
        $entry = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => $pack['name'],
            'commit' => str_repeat('a', 40), 'version' => $pack['version'], 'integrity' => $pack['integrity'], 'tarball' => $tarball];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root))->snapshot($entry);
        File::put($this->root.'/registry.json', json_encode(['fancy-pty' => $entry]));
        $before = File::get($this->root.'/registry.json');
        try {
            (new TerminalCandidates)->selected('pty');
            $this->fail('An artifact without its public entry was selected.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('is missing its main entry', $error->getMessage());
        }
        $this->assertSame($before, File::get($this->root.'/registry.json'));
        $this->assertDirectoryDoesNotExist($this->root.'/node_modules');
    }

    public function test_packed_file_limits_are_configurable_and_fail_before_installed_state_exists(): void
    {
        File::put($this->root.'/registry.json', json_encode(['fancy-pty' => $this->candidate('fancy-pty', '0.5.1')]));
        config(['lab.terminal.max_packed_files' => 1]);
        try {
            (new TerminalCandidates)->selected('pty');
            $this->fail('A configured terminal artifact bound was ignored.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('configured packed-file bounds', $error->getMessage());
        }
        $this->assertDirectoryDoesNotExist($this->root.'/node_modules');
    }

    private function candidate(string $repo, string $version): array
    {
        $name = '@particle-academy/'.$repo;
        $tarball = $this->root.'/'.$repo.'.tgz';
        $pack = NpmPackFixture::make($tarball, $name, $version,
            ['dist/index.cjs' => 'exports.open = () => "real";'], ['main' => 'dist/index.cjs']);
        $entry = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => $name,
            'commit' => str_repeat($repo === 'fancy-pty' ? 'b' : 'a', 40), 'version' => $version,
            'integrity' => $pack['integrity'], 'tarball' => $tarball];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root))->snapshot($entry);

        return $entry;
    }
}
