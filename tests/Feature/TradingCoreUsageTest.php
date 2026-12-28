<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\TradingCore\TradingCoreFixture;
use App\Lab\TradingCore\TradingCorePackages;
use App\Lab\TradingCore\TradingCoreUsage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class TradingCoreUsageTest extends TestCase
{
    private string $root;

    private string $directory;

    private array $fixture;

    private array $result;

    private array $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/trading-usage-'.bin2hex(random_bytes(5)));
        $this->directory = $this->root.'/runs/lane-42';
        config(['lab.kit_site.root' => $this->root, 'lab.trading_core.root' => $this->root.'/retained', 'lab.certify.candidates' => $this->root.'/state.json']);
        $code = '// Unicode source 😀'.str_repeat('x', 256);
        $tar = $this->root.'/retained/candidates/selected.tgz';
        $pack = NpmPackFixture::make($tar, TradingCorePackages::NAME, '0.2.1', ['dist/index.js' => $code]);
        $this->entry = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => TradingCorePackages::NAME, 'version' => '0.2.1',
            'commit' => str_repeat('a', 40), 'tarball' => $tar, 'integrity' => $pack['integrity']];
        $this->entry['artifact'] = (new FixtureCandidateHistory($this->root.'/retained/candidates'))->snapshot($this->entry);
        File::put($this->root.'/state.json', json_encode([TradingCorePackages::REPO => $this->entry], JSON_THROW_ON_ERROR));
        $host = $this->directory.'/fixture';
        $package = $host.'/node_modules/'.TradingCorePackages::NAME;
        File::ensureDirectoryExists($package.'/dist');
        File::put($package.'/package.json', (new \PharData($tar))['package/package.json']->getContent());
        File::put($package.'/dist/index.js', $code);
        File::copy(base_path('lanes/trading-core/consumer.mjs'), $host.'/consumer.mjs');
        $record = ['version' => '0.2.1', 'resolved' => 'file:'.$tar, 'integrity' => $pack['integrity']];
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            File::put($host.'/'.$file, json_encode(['lockfileVersion' => 3, 'packages' => ['node_modules/'.TradingCorePackages::NAME => $record]], JSON_THROW_ON_ERROR));
        }
        $this->fixture = ['dir' => $host, 'candidate' => TradingCoreFixture::selected(), 'consumer_sha256' => hash_file('sha256', $host.'/consumer.mjs')];
        $this->result = TradingCoreChecksTest::capture();
        $this->result['loaded_path'] = realpath($package.'/dist/index.js');
        $this->result['loaded_sha256'] = hash('sha256', $code);
        $length = intdiv(strlen(mb_convert_encoding($code, 'UTF-16LE', 'UTF-8')), 2);
        $functions = array_map(static fn (string $name): array => ['name' => $name, 'count' => 1, 'start' => 1, 'end' => $length],
            ['parseDecimal', 'formatDecimal', 'submittable', 'approve', 'newOrder', 'applyEvent', 'markExecutable',
                'impliedAvgPx', 'isReconciliationBreak', 'emptyPosition', 'applyFill', 'averagePrice', 'unrealised']);
        $this->result['measurement']['sources'] = [['package' => TradingCorePackages::NAME, 'package_root' => realpath($package),
            'path' => realpath($package.'/dist/index.js'), 'sha256' => hash('sha256', $code), 'functions' => $functions]];
        File::put($this->directory.'/trading-core-network.log', '');
        File::put($this->directory.'/trading-core-job.json', json_encode(['lane_id' => 42, 'fixture' => $this->fixture], JSON_THROW_ON_ERROR));
        $this->writeResult();
    }

    protected function tearDown(): void
    {
        $parent = realpath(storage_path('framework/testing'));
        $real = realpath($this->root);
        $this->assertIsString($parent);
        $this->assertIsString($real);
        $this->assertStringStartsWith($parent.DIRECTORY_SEPARATOR, $real);
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_only_completed_selected_byte_execution_earns_the_commit(): void
    {
        $this->assertSame([['repo' => TradingCorePackages::REPO, 'name' => TradingCorePackages::NAME,
            'ecosystem' => 'npm', 'version' => '0.2.1', 'reference' => str_repeat('a', 40)]], $this->used());
    }

    #[DataProvider('faults')]
    public function test_invalid_original_receipts_or_execution_cannot_earn_credit(string $fault): void
    {
        switch ($fault) {
            case 'import only': $this->result['measurement']['sources'] = [];
                break;
            case 'missing own method': array_pop($this->result['measurement']['sources'][0]['functions']);
                break;
            case 'startup only': $this->result['measurement']['sources'][0]['functions'] = [['name' => '', 'start' => 0, 'end' => 10, 'count' => 1]];
                break;
            case 'out of UTF16 range':
                foreach ($this->result['measurement']['sources'][0]['functions'] as &$function) {
                    $function['end'] = 100000;
                }
                unset($function);
                break;
            case 'wrong hash': $this->result['measurement']['sources'][0]['sha256'] = str_repeat('0', 64);
                break;
            case 'wrong owner': $this->result['measurement']['sources'][0]['package_root'] = $this->root;
                break;
            case 'wrong loaded root': $this->result['loaded_path'] = __FILE__;
                break;
            case 'selected bytes changed': File::append($this->result['loaded_path'], 'tampered');
                break;
            case 'selection removed': File::put($this->root.'/state.json', '{}');
                break;
            case 'selection changed':
                $entry = $this->entry;
                $entry['commit'] = str_repeat('b', 40);
                File::put($this->root.'/state.json', json_encode([TradingCorePackages::REPO => $entry]));
                break;
            case 'released outer ledger':
            case 'released hidden ledger':
                $file = $fault === 'released outer ledger' ? 'package-lock.json' : 'node_modules/.package-lock.json';
                $lock = json_decode(File::get($this->fixture['dir'].'/'.$file), true);
                $lock['packages']['node_modules/'.TradingCorePackages::NAME]['integrity'] = 'released';
                File::put($this->fixture['dir'].'/'.$file, json_encode($lock));
                break;
            case 'consumer replaced': File::append($this->fixture['dir'].'/consumer.mjs', 'changed');
                break;
        }
        $this->writeResult();
        $this->expectException(RuntimeException::class);
        $this->used();
    }

    public static function faults(): array
    {
        return array_map(static fn (string $fault): array => [$fault], ['import only', 'missing own method', 'startup only', 'out of UTF16 range',
            'wrong hash', 'wrong owner', 'wrong loaded root', 'selected bytes changed', 'selection removed', 'selection changed',
            'released outer ledger', 'released hidden ledger', 'consumer replaced']);
    }

    public function test_a_changed_original_result_is_refused_even_if_it_still_says_pass(): void
    {
        File::append($this->directory.'/trading-core-result.json', ' ');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('original consumer receipts');
        $this->used();
    }

    public function test_a_real_semantic_failure_earns_no_package_credit(): void
    {
        $this->result['precision']['average'] = '0.00';
        $this->writeResult();
        $this->assertSame([], $this->used());
    }

    public function test_a_network_attempt_cannot_be_hidden_by_an_empty_report_array(): void
    {
        File::put($this->directory.'/trading-core-network.log', 'blocked network call');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('network');
        $this->used();
    }

    public function test_restoration_preserves_the_previous_entry_artifact_and_other_selections(): void
    {
        Process::fake()->preventStrayProcesses();
        $history = new FixtureCandidateHistory($this->root.'/retained/candidates', $this->root);
        $old = $this->entry;
        $next = $old;
        $next['commit'] = str_repeat('b', 40);
        $next['restore'] = $history->remember($old);
        File::put($this->root.'/state.json', json_encode([TradingCorePackages::REPO => $next, 'another-package' => ['commit' => str_repeat('f', 40)]]));
        (new CandidateInstaller($this->root))->restore(TradingCorePackages::REPO);
        $this->assertSame($old, (new CandidateInstaller)->state()[TradingCorePackages::REPO]);
        $this->assertSame($old['artifact'], $history->snapshot($old));
        $this->assertSame(['commit' => str_repeat('f', 40)], (new CandidateInstaller)->state()['another-package']);
        Process::assertNothingRan();
    }

    private function writeResult(): void
    {
        $this->result['job_sha256'] = hash_file('sha256', $this->directory.'/trading-core-job.json');
        File::put($this->directory.'/trading-core-result.json', json_encode($this->result, JSON_THROW_ON_ERROR));
        File::put($this->directory.'/trading-core-driver-exit.json', json_encode(['exit' => 0,
            'result_sha256' => hash_file('sha256', $this->directory.'/trading-core-result.json')], JSON_THROW_ON_ERROR));
    }

    private function used(): array
    {
        return TradingCoreUsage::collect(['run_dir' => $this->directory, 'lane_id' => 42, 'trading_fixture' => $this->fixture, 'driver_exit' => 0]);
    }
}
