<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\LaravelHost\FmsHttpCandidate;
use App\Lab\LaravelHost\FmsHttpChecks;
use App\Lab\LaravelHost\FmsHttpUsage;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\FmsHttpCapture;
use Tests\TestCase;

/** Synthetic receipts validate settlement only, never stand in for native execution. */
final class FmsHttpUsageTest extends TestCase
{
    private string $root;

    private string $directory;

    private string $host;

    private array $result;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/fms-usage-'.bin2hex(random_bytes(5)));
        $this->directory = $this->root.'/runs/lane-42';
        $this->host = $this->root.'/host';
        $source = $this->root.'/candidates/selected';
        File::ensureDirectoryExists($source.'/src/Services');
        File::ensureDirectoryExists($source.'/src/Http/Middleware');
        File::put($source.'/composer.json', '{"name":"particle-academy/laravel-fms"}');
        foreach (['Services/FeatureManager', 'Http/Middleware/RequireFeature'] as $file) {
            File::put($source.'/src/'.$file.'.php', '<?php // synthetic parent source');
        }
        $entry = ['kind' => 'host-path', 'ecosystem' => 'packagist', 'name' => FmsHttpChecks::NAME,
            'commit' => str_repeat('a', 40), 'path' => $source, 'version' => '0.12.0'];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($entry);
        config(['lab.kit_site.root' => $this->root, 'lab.laravel_host.root' => $this->root, 'lab.certify.candidates' => $this->root.'/registry.json']);
        File::put($this->root.'/registry.json', json_encode([FmsHttpChecks::REPO => $entry]));
        File::copyDirectory($source, $this->host.'/vendor/particle-academy/laravel-fms');
        File::ensureDirectoryExists($this->host.'/vendor/composer');
        $record = ['name' => $entry['name'], 'version' => 'dev-lab-candidate', 'dist' => ['type' => 'path', 'url' => $source, 'reference' => str_repeat('c', 40)]];
        File::put($this->host.'/composer.lock', json_encode(['packages' => [$record]]));
        File::put($this->host.'/vendor/composer/installed.json', json_encode(['packages' => [$record]]));
        File::put($this->host.'/lab-candidates.json', json_encode([FmsHttpChecks::REPO => ['name' => $entry['name'], 'kind' => 'composer', 'commit' => $entry['commit'], 'path' => $source]]));
        $overlay = base_path('lanes/laravel-host/laravel-fms/host');
        $hashes = [];
        if (is_dir($overlay)) {
            foreach (File::allFiles($overlay, true) as $file) {
                $relative = str_replace('\\', '/', $file->getRelativePathname());
                File::ensureDirectoryExists(dirname($this->host.'/'.$relative));
                File::copy($file->getPathname(), $this->host.'/'.$relative);
                $hashes['host/'.$relative] = hash_file('sha256', $file->getPathname());
            }
        }
        $client = base_path('lanes/laravel-host/laravel-fms/live.php');
        if (is_file($client)) {
            $hashes['live.php'] = hash_file('sha256', $client);
        }
        ksort($hashes);
        File::ensureDirectoryExists($this->directory);
        $nonce = str_repeat('d', 64);
        $selected = FmsHttpCandidate::selected();
        File::put($this->directory.'/fms-job.json', json_encode(['schema' => 'flabs.fms-job.v1', 'lane_id' => 42, 'host' => $this->host,
            'selected' => $selected, 'nonce' => $nonce, 'source_hashes' => $hashes, 'trace_records' => 512]));
        $events = [];
        foreach (['canAccess' => true, 'isEntitled' => true, 'canConsume' => true, 'remaining' => 3, 'allow' => 200, 'deny' => 403] as $method => $value) {
            $middleware = in_array($method, ['allow', 'deny'], true);
            $file = $middleware ? 'src/Http/Middleware/RequireFeature.php' : 'src/Services/FeatureManager.php';
            $events[] = ['schema' => 'flabs.fms-parent-return.v1', 'index' => count($events) + 1, 'nonce_sha256' => hash('sha256', $nonce),
                'class' => $middleware ? 'ParticleAcademy\\Fms\\Http\\Middleware\\RequireFeature' : 'ParticleAcademy\\Fms\\Services\\FeatureManager',
                'method' => $middleware ? 'handle' : $method, 'file' => realpath($this->host.'/vendor/particle-academy/laravel-fms/'.$file),
                'sha256' => $selected['files'][$file], 'subject' => $method === 'deny' ? 'two' : 'one',
                'action' => $middleware ? ($method === 'allow' ? 'allow-one' : 'deny-two') : 'quota-one-0',
                'feature' => $middleware ? 'reports' : 'exports', 'value' => $middleware ? ['status' => $value] : $value];
        }
        File::put($this->directory.'/fms-execution.jsonl', implode("\n", array_map(static fn (array $event): string => json_encode($event, JSON_THROW_ON_ERROR), $events))."\n");
        $this->result = FmsHttpCapture::good();
        $this->result['execution'] = ['methods' => FmsHttpChecks::METHODS, 'records' => 6];
        $this->writeResult();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_settlement_recomputes_original_selected_parent_execution(): void
    {
        $this->assertSame([['repo' => FmsHttpChecks::REPO, 'name' => FmsHttpChecks::NAME, 'ecosystem' => 'packagist',
            'version' => '0.12.0', 'reference' => str_repeat('a', 40)]], $this->collect());
    }

    public static function faults(): array
    {
        return array_map(static fn (string $fault): array => [$fault], ['missing job', 'missing exit', 'changed result', 'driver failed',
            'foreign lane', 'foreign directory', 'foreign host', 'changed witness', 'import only', 'wrong nonce', 'untrusted observer',
            'missing source inventory', 'invalid trace bound', 'trace too large', 'released installed bytes']);
    }

    #[DataProvider('faults')]
    public function test_partial_foreign_or_tampered_receipts_never_earn_credit(string $fault): void
    {
        $summary = $this->summary();
        if ($fault === 'missing job') {
            File::delete($this->directory.'/fms-job.json');
        } elseif ($fault === 'missing exit') {
            File::delete($this->directory.'/fms-driver-exit.json');
        } elseif ($fault === 'changed result') {
            File::append($this->directory.'/fms-result.json', ' ');
        } elseif ($fault === 'driver failed') {
            $summary['driver_exit'] = 1;
        } elseif ($fault === 'foreign lane') {
            $summary['lane_id'] = 43;
        } elseif ($fault === 'foreign directory') {
            $summary['run_dir'] = $this->root;
        } elseif ($fault === 'foreign host') {
            $summary['project_dir'] = $this->root;
        } elseif ($fault === 'changed witness') {
            File::append($this->directory.'/fms-execution.jsonl', "\n");
        } elseif ($fault === 'import only') {
            File::put($this->directory.'/fms-execution.jsonl', '');
            $this->writeResult();
        } elseif ($fault === 'wrong nonce' || $fault === 'missing source inventory') {
            $job = json_decode(File::get($this->directory.'/fms-job.json'), true);
            $job[$fault === 'wrong nonce' ? 'nonce' : 'source_hashes'] = $fault === 'wrong nonce' ? str_repeat('e', 64) : [];
            File::put($this->directory.'/fms-job.json', json_encode($job));
            $this->writeResult();
        } elseif ($fault === 'untrusted observer') {
            File::ensureDirectoryExists($this->host.'/app/Lab');
            File::put($this->host.'/app/Lab/FmsTrace.php', '<?php // fabricated return values');
        } elseif ($fault === 'invalid trace bound') {
            config(['lab.laravel_host.fms_trace_records' => 0]);
        } elseif ($fault === 'trace too large') {
            config(['lab.laravel_host.fms_trace_bytes' => 1]);
        } elseif ($fault === 'released installed bytes') {
            File::append($this->host.'/vendor/particle-academy/laravel-fms/src/Services/FeatureManager.php', ' released');
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('FMS');
        FmsHttpUsage::collect($summary);
    }

    public function test_a_semantic_failure_cannot_be_overruled_by_a_pass_summary(): void
    {
        $this->result['live']['quota'][1]['body'] = '{"subject":"one","remaining":3}';
        $this->writeResult();
        $this->assertSame([], $this->collect());
    }

    private function writeResult(): void
    {
        $this->result['job_sha256'] = hash_file('sha256', $this->directory.'/fms-job.json');
        File::put($this->directory.'/fms-result.json', json_encode($this->result));
        File::put($this->directory.'/fms-driver-exit.json', json_encode(['exit' => 0,
            'result_sha256' => hash_file('sha256', $this->directory.'/fms-result.json'),
            'trace_sha256' => hash_file('sha256', $this->directory.'/fms-execution.jsonl')]));
    }

    private function summary(): array
    {
        return ['package' => FmsHttpChecks::REPO, 'run_dir' => $this->directory, 'lane_id' => 42, 'project_dir' => $this->host,
            'driver_exit' => 0, 'structural' => ['outcome' => 'pass']];
    }

    private function collect(): array
    {
        return FmsHttpUsage::collect($this->summary());
    }
}
