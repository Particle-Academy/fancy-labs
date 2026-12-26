<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class TerminalRestoreTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/terminal-restore-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root.'/candidates');
        config(['lab.terminal.root' => $this->root, 'lab.certify.candidates' => $this->root.'/registry.json']);
    }

    protected function tearDown(): void
    {
        $this->assertTrue(str_starts_with(realpath($this->root), realpath(storage_path('framework/testing')).DIRECTORY_SEPARATOR));
        $this->assertFalse(is_link($this->root));
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_the_actual_restore_route_returns_the_exact_previous_entry_and_retains_both_packs(): void
    {
        $before = $this->entry('before', str_repeat('a', 40));
        $after = $this->entry('after', str_repeat('b', 40));
        $after['restore'] = (new FixtureCandidateHistory($this->root.'/candidates'))->remember($before);
        File::put($this->root.'/registry.json', json_encode(['fancy-pty' => $after]));
        $bytes = [File::get($before['tarball']), File::get($after['tarball'])];
        (new CandidateInstaller)->restore('fancy-pty');
        $this->assertSame($before, (new CandidateInstaller)->state()['fancy-pty']);
        $this->assertSame($bytes, [File::get($before['tarball']), File::get($after['tarball'])]);
    }

    public function test_changed_previous_bytes_refuse_before_the_registry_or_current_pack_changes(): void
    {
        $before = $this->entry('before', str_repeat('a', 40));
        $after = $this->entry('after', str_repeat('b', 40));
        $after['restore'] = (new FixtureCandidateHistory($this->root.'/candidates'))->remember($before);
        File::put($this->root.'/registry.json', json_encode(['fancy-pty' => $after]));
        $registry = File::get($this->root.'/registry.json');
        $current = File::get($after['tarball']);
        File::append($before['tarball'], 'changed');
        try {
            (new CandidateInstaller)->restore('fancy-pty');
            $this->fail('Changed previous terminal bytes were restored.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('previous candidate bytes', $error->getMessage());
        }
        $this->assertSame($registry, File::get($this->root.'/registry.json'));
        $this->assertSame($current, File::get($after['tarball']));
    }

    private function entry(string $label, string $commit): array
    {
        $path = $this->root.'/candidates/'.$label.'.tgz';
        $pack = NpmPackFixture::make($path, '@particle-academy/fancy-pty', '0.5.1',
            ['dist/index.cjs' => 'exports.open = () => "'.$label.'";'], ['main' => 'dist/index.cjs']);
        $entry = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => $pack['name'],
            'commit' => $commit, 'version' => '0.5.1', 'integrity' => $pack['integrity'], 'tarball' => $path, 'original' => 'retained'];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($entry);

        return $entry;
    }
}
