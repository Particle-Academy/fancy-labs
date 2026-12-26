<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Screens\ScreensCandidate;
use App\Lab\Screens\ScreensFixture;
use App\Lab\Screens\ScreensRunner;
use Illuminate\Support\Facades\File;
use Phar;
use PharData;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ScreensCandidateTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/screens-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root.'/candidates');
        config(['lab.screens.root' => $this->root, 'lab.certify.candidates' => $this->root.'/registry.json']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_an_absent_selection_is_plain_but_a_bad_selection_cannot_fall_back(): void
    {
        $this->assertTrue(class_exists(ScreensCandidate::class), 'Screens candidate verification is missing.');
        $this->assertNull(ScreensCandidate::selected());
        File::put($this->root.'/registry.json', json_encode(['fancy-screens' => ['commit' => str_repeat('a', 40)]]));
        $this->expectException(RuntimeException::class);
        ScreensCandidate::selected();
    }

    public function test_exact_artifact_and_both_installed_ledgers_are_required(): void
    {
        $this->assertTrue(class_exists(ScreensCandidate::class), 'Screens candidate verification is missing.');
        $entry = $this->entry();
        File::put($this->root.'/registry.json', json_encode(['fancy-screens' => $entry]));
        $this->assertSame($entry['commit'], ScreensCandidate::selected()['commit']);
        $runtime = $this->runtime($entry);
        ScreensCandidate::verifyInstalled($runtime, $entry);
        File::put($runtime.'/node_modules/.package-lock.json', '{}');
        $this->expectException(RuntimeException::class);
        ScreensCandidate::verifyInstalled($runtime, $entry);
    }

    public function test_a_changed_executable_file_refuses_even_with_the_right_version_and_integrity(): void
    {
        $this->assertTrue(class_exists(ScreensCandidate::class), 'Screens candidate verification is missing.');
        $entry = $this->entry();
        $runtime = $this->runtime($entry);
        File::put($runtime.'/node_modules/@particle-academy/fancy-screens/dist/index.js', 'export const changed = true;');
        $this->expectException(RuntimeException::class);
        ScreensCandidate::verifyInstalled($runtime, $entry);
    }

    public function test_a_second_installed_copy_cannot_claim_the_top_level_commit(): void
    {
        $this->assertTrue(class_exists(ScreensCandidate::class), 'Screens candidate verification is missing.');
        $entry = $this->entry();
        $runtime = $this->runtime($entry);
        File::ensureDirectoryExists($runtime.'/node_modules/other/node_modules/@particle-academy/fancy-screens');
        File::put($runtime.'/node_modules/other/node_modules/@particle-academy/fancy-screens/package.json', '{}');
        $this->expectException(RuntimeException::class);
        ScreensCandidate::verifyInstalled($runtime, $entry);
    }

    public function test_missing_retained_history_is_not_manufactured_by_verification(): void
    {
        $this->assertTrue(class_exists(ScreensCandidate::class), 'Screens candidate verification is missing.');
        $entry = $this->entry();
        unset($entry['artifact']);
        $this->expectException(RuntimeException::class);
        ScreensCandidate::verify($entry);
    }

    public function test_restore_returns_the_exact_previous_entry_and_preserves_both_artifacts(): void
    {
        $previous = $this->entry();
        $history = new FixtureCandidateHistory($this->root.'/candidates');
        $previous['restore'] = $history->remember(null);
        $current = $previous;
        $current['commit'] = str_repeat('b', 40);
        $current['tarball'] = $this->root.'/candidates/next.tar.gz';
        copy($previous['tarball'], $current['tarball']);
        $current['artifact'] = $history->snapshot($current);
        $current['restore'] = $history->remember($previous);
        $encode = static fn (array $value): string => json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n";
        $before = $encode(['fancy-screens' => $previous]);
        File::put($this->root.'/registry.json', $encode(['fancy-screens' => $current]));
        $hashes = array_map(static fn (string $path): string => hash_file('sha256', $path), [$previous['tarball'], $current['tarball']]);
        (new CandidateInstaller)->restore('fancy-screens');
        $this->assertSame($before, File::get($this->root.'/registry.json'));
        $this->assertSame($hashes, array_map(static fn (string $path): string => hash_file('sha256', $path), [$previous['tarball'], $current['tarball']]));

        File::put($this->root.'/registry.json', $encode(['fancy-screens' => $current]));
        File::append($previous['tarball'], 'changed');
        $unchanged = File::get($this->root.'/registry.json');
        try {
            (new CandidateInstaller)->restore('fancy-screens');
            $this->fail('A changed predecessor must refuse.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('previous candidate bytes', $error->getMessage());
            $this->assertSame($unchanged, File::get($this->root.'/registry.json'));
            $this->assertFileExists($current['tarball']);
        }
    }

    public function test_retained_cache_reuse_verifies_sources_and_never_rebuilds_over_a_mismatch(): void
    {
        $entry = $this->entry();
        File::put($this->root.'/registry.json', json_encode(['fancy-screens' => $entry]));
        $fixture = new class($entry) extends ScreensFixture
        {
            public int $builds = 0;

            public function __construct(private array $entry) {}

            protected function installAndBuild(string $dir, callable $say): void
            {
                $this->builds++;
                foreach ([$dir, $dir.'/adapter'] as $consumer) {
                    foreach (ScreensCandidate::files($this->entry) as $path => $bytes) {
                        $target = $consumer.'/node_modules/'.$this->entry['name'].'/'.$path;
                        File::ensureDirectoryExists(dirname($target));
                        File::put($target, $bytes);
                    }
                    $lock = ['packages' => ['node_modules/'.$this->entry['name'] => ['version' => $this->entry['version'], 'integrity' => $this->entry['integrity']]]];
                    File::put($consumer.'/package-lock.json', json_encode($lock));
                    File::put($consumer.'/node_modules/.package-lock.json', json_encode($lock));
                    File::ensureDirectoryExists($consumer.'/node_modules/unit-peer');
                    File::put($consumer.'/node_modules/unit-peer/index.js', 'export const unchanged = true;');
                }
                File::ensureDirectoryExists($dir.'/adapter/node_modules/unit-peer');
                File::put($dir.'/adapter/node_modules/unit-peer/index.js', 'export const unchanged = true;');
                File::ensureDirectoryExists($dir.'/dist');
                File::put($dir.'/dist/index.html', '<title>unit construction double</title>');
            }
        };
        $built = $fixture->ensure();
        $judged = (new ScreensRunner)->judge(ScreensBenchmarkTest::observed(), $built);
        $this->assertSame([], $judged['failures']);
        $this->assertSame(str_repeat('a', 40), array_column($judged['used_packages'], 'reference', 'repo')['fancy-screens']);
        $unexpected = ScreensBenchmarkTest::observed();
        $unexpected['coverage']['packages'][] = '@particle-academy/react-fancy';
        $refused = (new ScreensRunner)->judge($unexpected, $built);
        $this->assertSame([], $refused['used_packages'], 'A measured package outside this consumer must fail instead of disappearing.');
        $this->assertContains('coverage', array_column($refused['failures'], 'check'));
        foreach (['adapter/ssr.mjs', 'adapter/node_modules/'.$entry['name'].'/dist/index.js'] as $relative) {
            $path = $built['dir'].'/'.$relative;
            $before = File::get($path);
            try {
                File::append($path, ' /* changed after construction */');
                $this->assertSame([], (new ScreensRunner)->judge(ScreensBenchmarkTest::observed(), $built)['used_packages'], $relative);
            } finally {
                File::put($path, $before);
            }
        }
        foreach (['node_modules/unit-peer/index.js', 'adapter/node_modules/unit-peer/index.js'] as $relative) {
            $peer = $built['dir'].'/'.$relative;
            $before = File::get($peer);
            try {
                File::append($peer, ' /* changed peer */');
                try {
                    $fixture->ensure();
                    $this->fail('Dependency changes must refuse cache reuse: '.$relative);
                } catch (RuntimeException $error) {
                    $this->assertStringContainsString('dependency bytes', $error->getMessage());
                }
            } finally {
                File::put($peer, $before);
            }
        }
        $wrongVersion = ScreensBenchmarkTest::observed();
        $wrongVersion['version'] = '0.7.0';
        $this->assertSame([], (new ScreensRunner)->judge($wrongVersion, $built)['used_packages']);
        $this->assertSame($built['key'], $fixture->ensure()['key']);
        $this->assertSame(1, $fixture->builds);
        $other = $entry;
        $other['commit'] = str_repeat('b', 40);
        $this->assertNotSame($fixture->key($entry), $fixture->key($other));
        File::append($built['dir'].'/app/main.tsx', "\n// changed after construction\n");
        $this->assertSame([], (new ScreensRunner)->judge(ScreensBenchmarkTest::observed(), $built)['used_packages']);
        try {
            $fixture->ensure();
            $this->fail('A changed retained app must refuse instead of resealing.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('source bytes changed', $error->getMessage());
            $this->assertSame(1, $fixture->builds);
        }
    }

    public function test_a_linked_fixture_parent_refuses_before_writing_any_build_file(): void
    {
        $entry = $this->entry();
        File::put($this->root.'/registry.json', json_encode(['fancy-screens' => $entry]));
        $outside = $this->root.'/outside';
        File::ensureDirectoryExists($outside);
        $link = $this->root.'/fixture';
        (new Process([(string) config('lab.lanes.node'), '-e', 'require("node:fs").symlinkSync(process.argv[1],process.argv[2],"junction")', $outside, $link]))->mustRun();
        $fixture = new class extends ScreensFixture
        {
            protected function installAndBuild(string $dir, callable $say): void
            {
                throw new RuntimeException('Build reached through linked parent.');
            }
        };
        $refusal = null;
        try {
            $fixture->ensure();
        } catch (\Throwable $error) {
            $refusal = $error;
        } finally {
            if (PHP_OS_FAMILY === 'Windows') {
                rmdir($link);
            } else {
                unlink($link);
            }
        }
        $this->assertInstanceOf(RuntimeException::class, $refusal, 'A linked fixture parent must refuse before filesystem work.');
        $this->assertStringContainsString('linked fixture', $refusal->getMessage());
        $this->assertSame([], glob($outside.'/*'));
    }

    private function entry(): array
    {
        $tar = $this->root.'/candidates/screens.tar';
        $archive = new PharData($tar);
        $archive->addFromString('package/package.json', json_encode(['name' => '@particle-academy/fancy-screens', 'version' => '0.7.1', 'type' => 'module',
            'peerDependencies' => ['react' => '^19', 'react-dom' => '^19', 'zustand' => '^5', '@particle-academy/react-fancy' => '>=3']]));
        $archive->addFromString('package/dist/index.js', 'export const screen = true;');
        $archive->compress(Phar::GZ);
        unset($archive);
        $entry = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => '@particle-academy/fancy-screens',
            'commit' => str_repeat('a', 40), 'tarball' => $tar.'.gz', 'version' => '0.7.1',
            'integrity' => 'sha512-'.base64_encode(hash_file('sha512', $tar.'.gz', true))];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($entry);

        return $entry;
    }

    private function runtime(array $entry): string
    {
        $dir = $this->root.'/fixture';
        foreach (ScreensCandidate::files($entry) as $path => $bytes) {
            $target = $dir.'/node_modules/'.$entry['name'].'/'.$path;
            File::ensureDirectoryExists(dirname($target));
            File::put($target, $bytes);
        }
        $lock = ['packages' => ['node_modules/'.$entry['name'] => ['version' => $entry['version'], 'integrity' => $entry['integrity']]]];
        File::put($dir.'/package-lock.json', json_encode($lock));
        File::put($dir.'/node_modules/.package-lock.json', json_encode($lock));

        return $dir;
    }
}
