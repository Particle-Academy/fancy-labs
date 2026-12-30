<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\LaravelHost\TeachersAidCandidate;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class TeachersAidCandidateTest extends TestCase
{
    private string $root;

    private array $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/teacher-candidate-'.bin2hex(random_bytes(5)));
        $path = $this->root.'/candidates/composer/teachers-aid-'.str_repeat('a', 12);
        File::ensureDirectoryExists($path.'/src');
        File::put($path.'/composer.json', json_encode(['name' => 'particle-academy/teachers-aid']));
        File::put($path.'/src/Fixture.php', '<?php /* Synthetic byte-proof fixture, not execution evidence. */');
        $this->entry = ['repo' => 'teachers-aid', 'kind' => 'host-path', 'ecosystem' => 'packagist', 'name' => 'particle-academy/teachers-aid',
            'path' => $path, 'version' => '0.3.0', 'commit' => str_repeat('a', 40)];
        $this->entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->entry);
        config(['lab.laravel_host.root' => $this->root, 'lab.certify.candidates' => $this->root.'/registry.json']);
        $this->registry();
    }

    protected function tearDown(): void
    {
        try {
            File::deleteDirectory($this->root);
        } finally {
            parent::tearDown();
        }
    }

    public function test_selected_artifact_lock_installed_record_and_marker_all_agree(): void
    {
        $selected = TeachersAidCandidate::selected();
        $host = $this->host($selected);
        TeachersAidCandidate::verifyHost($host, $selected);
        $this->assertSame(str_repeat('a', 40), $selected['commit']);
        $this->assertArrayHasKey('src/Fixture.php', $selected['files']);
        $this->assertSame(64, strlen($selected['tree_sha256']));
    }

    public static function badSelections(): array
    {
        return ['not installed' => [null, null], 'another kind' => ['kind', 'npm'], 'wrong ecosystem' => ['ecosystem', 'npm'],
            'wrong name' => ['name', 'particle-academy/another-package'], 'unverifiable commit' => ['commit', 'main'], 'changed artifact' => ['artifact', []]];
    }

    #[DataProvider('badSelections')]
    public function test_an_unverifiable_selection_is_refused(?string $field, mixed $value): void
    {
        if ($field === null) {
            File::put($this->root.'/registry.json', '{}');
        } else {
            $this->entry[$field] = $value;
            $this->registry();
        }
        $this->expectException(RuntimeException::class);
        TeachersAidCandidate::selected();
    }

    public function test_retained_bytes_cannot_change_after_capture(): void
    {
        $selected = TeachersAidCandidate::selected();
        $host = $this->host($selected);
        File::append($this->entry['path'].'/src/Fixture.php', ' changed');
        $this->expectException(RuntimeException::class);
        TeachersAidCandidate::verifyHost($host, $selected);
    }

    public static function hostDefects(): array
    {
        return ['installed bytes' => ['bytes'], 'metadata disagreement' => ['metadata'], 'released distribution' => ['release'],
            'wrong retained path' => ['path'], 'marker commit' => ['commit'], 'marker source hash' => ['hash'], 'duplicate package record' => ['duplicate']];
    }

    #[DataProvider('hostDefects')]
    public function test_a_release_changed_install_or_wrong_commit_cannot_pass(string $defect): void
    {
        $selected = TeachersAidCandidate::selected();
        $host = $this->host($selected);
        $lock = json_decode(File::get($host.'/composer.lock'), true);
        $installed = json_decode(File::get($host.'/vendor/composer/installed.json'), true);
        $marker = json_decode(File::get($host.'/lab-candidates.json'), true);
        if ($defect === 'bytes') {
            File::append($host.'/vendor/particle-academy/teachers-aid/src/Fixture.php', ' substituted');
        } elseif ($defect === 'metadata') {
            $installed['packages'][0]['version'] = '0.2.0';
        } elseif ($defect === 'release') {
            $lock['packages'][0]['dist']['type'] = $installed['packages'][0]['dist']['type'] = 'zip';
        } elseif ($defect === 'path') {
            $lock['packages'][0]['dist']['url'] = $installed['packages'][0]['dist']['url'] = $host;
        } elseif ($defect === 'commit') {
            $marker['teachers-aid']['commit'] = str_repeat('b', 40);
        } elseif ($defect === 'hash') {
            $marker['teachers-aid']['tree_sha256'] = str_repeat('0', 64);
        } else {
            $lock['packages'][] = $lock['packages'][0];
        }
        File::put($host.'/composer.lock', json_encode($lock));
        File::put($host.'/vendor/composer/installed.json', json_encode($installed));
        File::put($host.'/lab-candidates.json', json_encode($marker));
        $this->expectException(RuntimeException::class);
        TeachersAidCandidate::verifyHost($host, $selected);
    }

    private function registry(): void
    {
        File::put($this->root.'/registry.json', json_encode(['teachers-aid' => $this->entry]));
    }

    private function host(array $selected): string
    {
        $host = $this->root.'/host';
        File::ensureDirectoryExists($host.'/vendor/composer');
        File::copyDirectory($selected['path'], $host.'/vendor/particle-academy/teachers-aid');
        $record = ['name' => 'particle-academy/teachers-aid', 'version' => 'dev-lab-candidate',
            'dist' => ['type' => 'path', 'url' => $selected['path'], 'reference' => 'fixture-path-reference']];
        File::put($host.'/composer.lock', json_encode(['packages' => [$record]]));
        File::put($host.'/vendor/composer/installed.json', json_encode(['packages' => [$record]]));
        File::put($host.'/lab-candidates.json', json_encode(['teachers-aid' => ['name' => $selected['name'], 'kind' => 'composer',
            'path' => $selected['path'], 'commit' => $selected['commit'], 'tree_sha256' => $selected['tree_sha256']]]));

        return $host;
    }
}
