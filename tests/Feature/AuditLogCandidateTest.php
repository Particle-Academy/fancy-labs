<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Lanes\LabRuns;
use App\Lab\LaravelHost\AuditLogCandidate;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class AuditLogCandidateTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private array $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/audit-proof-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root.'/src');
        File::put($this->root.'/src/composer.json', '{"name":"particle-academy/fancy-audit-log"}');
        File::put($this->root.'/src/Engine.php', '<?php // selected package code');
        $this->entry = ['name' => 'particle-academy/fancy-audit-log', 'kind' => 'host-path', 'ecosystem' => 'packagist',
            'path' => $this->root.'/src', 'commit' => str_repeat('a', 40), 'version' => '0.1.0'];
        $this->entry['artifact'] = (new FixtureCandidateHistory($this->root))->snapshot($this->entry);
        config(['lab.certify.candidates' => $this->root.'/registry.json']);
        File::put($this->root.'/registry.json', json_encode(['fancy-audit-log' => $this->entry]));
        File::copyDirectory($this->root.'/src', $this->root.'/host/vendor/particle-academy/fancy-audit-log');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_the_selected_bytes_and_exact_measured_commit_are_required(): void
    {
        $proof = AuditLogCandidate::selected();
        AuditLogCandidate::verify($this->root.'/host', [['repo' => 'fancy-audit-log', 'reference' => str_repeat('a', 40)]], $proof);
        $this->assertSame(str_repeat('a', 40), $proof['commit']);
        $this->assertCount(2, $proof['files']);
    }

    public function test_the_worker_rechecks_the_audit_log_bytes_before_persisting_credit(): void
    {
        Queue::fake();
        $host = $this->root.'/host';
        File::ensureDirectoryExists($host.'/vendor/composer');
        $packages = [['name' => $this->entry['name'], 'version' => '0.1.0',
            'source' => ['url' => 'https://github.com/Particle-Academy/fancy-audit-log', 'reference' => $this->entry['commit']]]];
        File::put($host.'/composer.lock', json_encode(['packages' => $packages]));
        File::put($host.'/vendor/composer/installed.json', json_encode(['packages' => $packages]));
        $tests = new LabTests;
        $row = $tests->findBySlug('audit-log-host-v1');
        $tests->approveAsAgent($row['id'], 'test', 'selected-byte persistence control');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'audit-log-v1']], reviewPolicy: 'checks');
        $proof = AuditLogCandidate::selected();
        $summary = ['package' => 'fancy-audit-log', 'project_dir' => $host, 'loaded' => [$this->entry['name']],
            'selected_candidate' => ['repo' => 'fancy-audit-log', 'commit' => $proof['commit'], 'tree_sha256' => $proof['tree_sha256']]];
        $used = new \ReflectionMethod(RunLaneJob::class, 'used');
        $job = new RunLaneJob($run['lanes'][0]['id']);
        $stack = ['instrument' => 'laravel-host'];
        $good = $used->invoke($job, $stack, $summary);
        $this->assertSame($this->entry['commit'], array_column($good, 'reference', 'repo')['fancy-audit-log'] ?? null);
        File::append($host.'/vendor/particle-academy/fancy-audit-log/Engine.php', ' // changed after capture');
        $bad = $used->invoke($job, $stack, $summary);
        $this->assertArrayNotHasKey('fancy-audit-log', array_column($bad, 'reference', 'repo'));
        $this->assertStringContainsString('audit-log', $bad['error'] ?? '');
    }

    public static function defects(): array
    {
        return ['released code' => ['released'], 'not loaded' => ['not-loaded'], 'tampered installed bytes' => ['installed'],
            'tampered retained bytes' => ['retained'], 'missing registry selection' => ['missing'], 'wrong manifest identity' => ['manifest']];
    }

    #[DataProvider('defects')]
    public function test_wrong_or_unmeasured_candidate_refuses_without_changing_registry(string $mode): void
    {
        $proof = AuditLogCandidate::selected();
        $used = [['repo' => 'fancy-audit-log', 'reference' => str_repeat($mode === 'released' ? 'b' : 'a', 40)]];
        if ($mode === 'not-loaded') {
            $used = [];
        }
        if ($mode === 'installed') {
            File::append($this->root.'/host/vendor/particle-academy/fancy-audit-log/Engine.php', 'changed');
        }
        if ($mode === 'retained') {
            File::append($this->root.'/src/Engine.php', 'changed');
        }
        if ($mode === 'manifest') {
            File::put($this->root.'/src/composer.json', '{"name":"particle-academy/something-else"}');
            $this->entry['artifact'] = (new FixtureCandidateHistory($this->root))->snapshot($this->entry);
            File::put($this->root.'/registry.json', json_encode(['fancy-audit-log' => $this->entry]));
        }
        if ($mode === 'missing') {
            File::put($this->root.'/registry.json', '{}');
        }
        $before = File::get($this->root.'/registry.json');
        try {
            if (in_array($mode, ['manifest', 'missing'], true)) {
                AuditLogCandidate::selected();
            } else {
                AuditLogCandidate::verify($this->root.'/host', $used, $proof);
            }
            $this->fail('Wrong candidate provenance was accepted.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('audit-log', $e->getMessage());
        }
        $this->assertSame($before, File::get($this->root.'/registry.json'));
    }
}
