<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\LaravelHost\FmsHttpCandidate;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class FmsHttpCandidateTest extends TestCase
{
    private string $root;

    private array $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/fms-selected-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root.'/candidates/source/src');
        File::put($this->root.'/candidates/source/composer.json', '{"name":"particle-academy/laravel-fms"}');
        File::put($this->root.'/candidates/source/src/Engine.php', '<?php // selected fixture bytes');
        $this->entry = ['kind' => 'host-path', 'ecosystem' => 'packagist', 'name' => 'particle-academy/laravel-fms',
            'path' => $this->root.'/candidates/source', 'version' => '0.12.0', 'commit' => str_repeat('a', 40)];
        $this->entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->entry);
        config(['lab.laravel_host.root' => $this->root, 'lab.certify.candidates' => $this->root.'/registry.json']);
        File::put($this->root.'/registry.json', json_encode(['laravel-feature-management-system' => $this->entry]));
        File::copyDirectory($this->entry['path'], $this->root.'/host/vendor/particle-academy/laravel-fms');
        File::ensureDirectoryExists($this->root.'/host/vendor/composer');
        $record = ['name' => $this->entry['name'], 'version' => 'dev-main', 'dist' => ['type' => 'path', 'url' => $this->entry['path'], 'reference' => str_repeat('c', 40)]];
        File::put($this->root.'/host/composer.lock', json_encode(['packages' => [$record], 'packages-dev' => []]));
        File::put($this->root.'/host/vendor/composer/installed.json', json_encode(['packages' => [$record]]));
        File::put($this->root.'/host/lab-candidates.json', json_encode(['laravel-feature-management-system' => ['name' => $this->entry['name'],
            'kind' => 'composer', 'commit' => $this->entry['commit'], 'path' => $this->entry['path']]]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_both_composer_records_the_retained_tree_and_installed_bytes_agree(): void
    {
        $selected = FmsHttpCandidate::selected();
        FmsHttpCandidate::verify($this->root.'/host', $selected);
        $this->assertSame(str_repeat('a', 40), $selected['commit']);
        $this->assertCount(2, $selected['files']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $selected['tree_sha256']);
    }

    public function test_restoration_preserves_exact_predecessor_bytes_other_selections_and_shared_dependencies(): void
    {
        Process::fake()->preventStrayProcesses();
        $history = new FixtureCandidateHistory($this->root.'/candidates', $this->root);
        $old = $this->entry;
        $new = $old;
        $new['commit'] = str_repeat('b', 40);
        $new['restore'] = $history->remember($old);
        $other = ['commit' => str_repeat('f', 40)];
        File::put($this->root.'/registry.json', json_encode(['laravel-feature-management-system' => $new, 'another-package' => $other]));
        $before = hash_file('sha256', $this->root.'/host/composer.lock');
        (new CandidateInstaller($this->root))->restore('laravel-feature-management-system');
        $this->assertSame($old, (new CandidateInstaller)->state()['laravel-feature-management-system']);
        $this->assertSame($old['artifact'], $history->snapshot($old));
        $this->assertSame($other, (new CandidateInstaller)->state()['another-package']);
        $this->assertSame($before, hash_file('sha256', $this->root.'/host/composer.lock'));
        Process::assertNothingRan();
    }

    public static function faults(): array
    {
        return ['no selection' => ['missing'], 'changed retained tree' => ['retained'], 'wrong package manifest' => ['manifest'],
            'released lock copy' => ['lock'], 'different installed record' => ['installed-record'], 'changed installed file' => ['installed-bytes'],
            'released host marker' => ['host-marker'], 'selection changed after capture' => ['changed-selection'], 'duplicate record' => ['duplicate'],
            'malformed metadata' => ['invalid-json'], 'invalid metadata bound' => ['invalid-bound'],
            'selection path changed after capture' => ['changed-path'], 'selection version changed after capture' => ['changed-version']];
    }

    #[DataProvider('faults')]
    public function test_a_wrong_or_changed_candidate_refuses_without_changing_the_registry(string $fault): void
    {
        $host = $this->root.'/host';
        $selected = FmsHttpCandidate::selected();
        if ($fault === 'missing') {
            File::put($this->root.'/registry.json', '{}');
        } elseif ($fault === 'retained') {
            File::append($this->entry['path'].'/src/Engine.php', ' changed');
        } elseif ($fault === 'manifest') {
            File::put($this->entry['path'].'/composer.json', '{"name":"particle-academy/other-package"}');
            $this->entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->entry);
            File::put($this->root.'/registry.json', json_encode(['laravel-feature-management-system' => $this->entry]));
        } elseif ($fault === 'installed-bytes') {
            File::append($host.'/vendor/particle-academy/laravel-fms/src/Engine.php', ' released code');
        } elseif ($fault === 'host-marker') {
            $marker = json_decode(File::get($host.'/lab-candidates.json'), true);
            $marker['laravel-feature-management-system']['commit'] = str_repeat('b', 40);
            File::put($host.'/lab-candidates.json', json_encode($marker));
        } elseif ($fault === 'changed-selection') {
            $this->entry['commit'] = str_repeat('b', 40);
            $this->entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->entry);
            File::put($this->root.'/registry.json', json_encode(['laravel-feature-management-system' => $this->entry]));
        } elseif ($fault === 'changed-path' || $fault === 'changed-version') {
            if ($fault === 'changed-path') {
                File::copyDirectory($this->entry['path'], $this->root.'/candidates/other');
                $this->entry['path'] = $this->root.'/candidates/other';
            } else {
                $this->entry['version'] = '0.13.0';
            }
            $this->entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->entry);
            File::put($this->root.'/registry.json', json_encode(['laravel-feature-management-system' => $this->entry]));
        } elseif ($fault === 'invalid-json') {
            File::put($host.'/composer.lock', '{');
        } elseif ($fault === 'invalid-bound') {
            config(['lab.laravel_host.fms_receipt_bytes' => 0]);
        } else {
            $file = $fault === 'installed-record' ? $host.'/vendor/composer/installed.json' : $host.'/composer.lock';
            $records = json_decode(File::get($file), true);
            if ($fault === 'duplicate') {
                $records['packages'][] = $records['packages'][0];
            } else {
                $records['packages'][0]['dist'] = ['type' => 'zip', 'url' => 'https://example.test/released.zip', 'reference' => str_repeat('b', 40)];
            }
            File::put($file, json_encode($records));
        }
        $before = File::get($this->root.'/registry.json');
        $caught = null;
        try {
            FmsHttpCandidate::verify($host, $selected);
        } catch (RuntimeException $error) {
            $caught = $error;
        }
        $this->assertInstanceOf(RuntimeException::class, $caught, 'Wrong FMS candidate was accepted.');
        $this->assertStringContainsString('FMS', $caught->getMessage());
        $this->assertSame($before, File::get($this->root.'/registry.json'));
    }
}
