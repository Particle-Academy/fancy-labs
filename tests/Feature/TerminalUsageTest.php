<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Terminal\TerminalUsage;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\Support\TerminalFixtureInstaller;
use Tests\TestCase;

final class TerminalUsageTest extends TestCase
{
    private string $root;

    private array $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/terminal-usage-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root);
        config(['lab.terminal.root' => $this->root, 'lab.certify.candidates' => $this->root.'/registry.json']);
        $path = $this->root.'/candidate.tgz';
        $pack = NpmPackFixture::make($path, '@particle-academy/fancy-pty', '0.5.1',
            ['dist/index.cjs' => 'exports.open = function open() { return "real"; };'], ['main' => 'dist/index.cjs']);
        $entry = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => $pack['name'],
            'commit' => str_repeat('b', 40), 'version' => '0.5.1', 'integrity' => $pack['integrity'], 'tarball' => $path];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root))->snapshot($entry);
        File::put($this->root.'/registry.json', json_encode(['fancy-pty' => $entry]));
        $this->fixture = (new TerminalFixtureInstaller)->ensure('pty');
    }

    protected function tearDown(): void
    {
        $this->assertTrue(str_starts_with(realpath($this->root), realpath(storage_path('framework/testing')).DIRECTORY_SEPARATOR));
        $this->assertFalse(is_link($this->root));
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_credit_is_bound_to_the_captured_selected_bytes_and_not_a_later_registry_selection(): void
    {
        $report = $this->report();
        File::put($this->root.'/registry.json', '{}');
        $used = TerminalUsage::collect($this->fixture, $report, 0, $this->root.'/run');
        $this->assertSame([['repo' => 'fancy-pty', 'name' => '@particle-academy/fancy-pty', 'ecosystem' => 'npm',
            'version' => '0.5.1', 'reference' => str_repeat('b', 40)]], $used);
    }

    public function test_missing_execution_or_a_nonzero_native_exit_cannot_earn_credit(): void
    {
        foreach (['unexecuted', 'nonzero'] as $case) {
            $report = $this->report();
            if ($case === 'unexecuted') {
                $report['functions']['pty'] = [];
                $report['executed']['pty'] = 0;
            }
            try {
                TerminalUsage::collect($this->fixture, $report, $case === 'nonzero' ? 1 : 0, $this->root.'/run');
                $this->fail('Unmeasured terminal output earned candidate credit.');
            } catch (RuntimeException $error) {
                $this->assertNotSame('', $error->getMessage());
            }
        }
    }

    public function test_source_changed_after_capture_is_refused_without_repair(): void
    {
        $path = $this->fixture['dir'].'/node_modules/@particle-academy/fancy-pty/dist/index.cjs';
        File::append($path, '// changed');
        $this->expectException(RuntimeException::class);
        TerminalUsage::collect($this->fixture, $this->report(), 0, $this->root.'/run');
    }

    public function test_a_range_outside_the_actual_selected_file_is_refused(): void
    {
        $report = $this->report();
        $report['functions']['pty'][0]['end'] = 999999;
        $this->expectException(RuntimeException::class);
        TerminalUsage::collect($this->fixture, $report, 0, $this->root.'/run');
    }

    private function report(): array
    {
        [$report] = TerminalChecksTest::good();
        $selected = $this->fixture['selected']['pty'];
        $report['packages']['pty'] = array_intersect_key($selected, array_flip(['name', 'commit', 'integrity']));
        $report['functions']['pty'][0]['sha256'] = $selected['files']['dist/index.cjs'];

        return $report;
    }
}
