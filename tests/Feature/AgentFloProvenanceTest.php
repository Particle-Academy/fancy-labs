<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use LabAgentFlo\Provenance;
use RuntimeException;
use Tests\TestCase;

final class AgentFloProvenanceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/flo-proof-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root.'/vendor/particle-academy/agent-flo/src');
        File::ensureDirectoryExists($this->root.'/vendor/composer');
        $file = base_path('lanes/agent-flo/host/Provenance.php');
        if (is_file($file)) {
            require_once $file;
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function fixture(): array
    {
        $this->assertTrue(class_exists(Provenance::class), 'Agent-flo commit provenance is not implemented.');
        $code = "<?php\n// An owned source fixture, never executed.\n";
        File::put($this->root.'/vendor/particle-academy/agent-flo/src/AgentFlo.php', $code);
        $record = ['name' => 'particle-academy/agent-flo', 'commit' => str_repeat('a', 40),
            'version' => '0.1.0', 'path' => $this->root.'/snapshot', 'files' => ['src/AgentFlo.php' => hash('sha256', $code)]];
        $package = ['name' => $record['name'], 'version' => $record['version'],
            'dist' => ['type' => 'path', 'url' => $record['path'], 'reference' => $record['commit']]];
        $lock = ['packages' => [$package,
            ['name' => 'particle-academy/prism', 'version' => 'v0.156.4'],
            ['name' => 'particle-academy/prism-harness', 'version' => 'v0.26.12']]];
        File::put($this->root.'/composer.lock', json_encode($lock, JSON_THROW_ON_ERROR));
        File::put($this->root.'/vendor/composer/installed.json', json_encode($lock, JSON_THROW_ON_ERROR));

        return $record;
    }

    public function test_the_host_proves_its_candidate_and_approved_dependency_floors(): void
    {
        $record = $this->fixture();
        $proof = Provenance::installed($this->root, $record);
        $this->assertSame($record['commit'], $proof['commit']);
        $this->assertSame('v0.156.4', $proof['dependencies']['particle-academy/prism']);
        $this->assertSame('v0.26.12', $proof['dependencies']['particle-academy/prism-harness']);
    }

    public function test_a_different_installed_commit_refuses_before_dispatch(): void
    {
        $record = $this->fixture();
        $file = $this->root.'/vendor/composer/installed.json';
        File::put($file, str_replace($record['commit'], str_repeat('b', 40), File::get($file)));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('installed.json');
        Provenance::installed($this->root, $record);
    }

    public function test_changed_selected_code_refuses_even_when_the_metadata_matches(): void
    {
        $record = $this->fixture();
        File::append($this->root.'/vendor/particle-academy/agent-flo/src/AgentFlo.php', '// changed');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('source bytes');
        Provenance::installed($this->root, $record);
    }

    public function test_a_new_unrecorded_source_file_refuses(): void
    {
        $record = $this->fixture();
        File::put($this->root.'/vendor/particle-academy/agent-flo/src/Extra.php', '<?php');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('source bytes');
        Provenance::installed($this->root, $record);
    }

    public function test_an_old_security_floor_cannot_be_used_by_the_reference(): void
    {
        $record = $this->fixture();
        foreach (['composer.lock', 'vendor/composer/installed.json'] as $relative) {
            $file = $this->root.'/'.$relative;
            File::put($file, str_replace('v0.156.4', 'v0.156.3', File::get($file)));
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('prism must resolve at least 0.156.4');
        Provenance::installed($this->root, $record);
    }

    public function test_a_host_identity_includes_selected_bytes_the_entire_lock_and_driver(): void
    {
        $record = $this->fixture();
        $lock = File::get($this->root.'/composer.lock');
        $key = Provenance::key($record, $lock, 'driver-one');
        $changed = $record;
        $changed['commit'] = str_repeat('b', 40);
        $this->assertNotSame($key, Provenance::key($changed, $lock, 'driver-one'));
        $this->assertNotSame($key, Provenance::key($record, $lock."\n", 'driver-one'));
        $this->assertNotSame($key, Provenance::key($record, $lock, 'driver-two'));
        $changed = $record;
        $changed['files']['src/AgentFlo.php'] = str_repeat('c', 64);
        $this->assertNotSame($key, Provenance::key($changed, $lock, 'driver-one'));
    }
}
