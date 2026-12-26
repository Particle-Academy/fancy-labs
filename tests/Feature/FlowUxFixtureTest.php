<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\FlowUx\FlowUxFixture;
use App\Lab\Gc\SafePaths;
use Illuminate\Support\Facades\File;
use PharData;
use Tests\TestCase;

final class FlowUxFixtureTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/flow-ux-fixture-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root);
        config(['lab.flow_ux.root' => $this->root.'/derived']);
    }

    protected function tearDown(): void
    {
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public function test_the_selected_packed_bytes_replace_only_auto_common_in_an_isolated_runtime(): void
    {
        [$source, $candidate] = $this->fixture();
        $before = hash_file('sha256', $source.'/node_modules/@particle-academy/fancy-auto-common/index.mjs');
        $fixture = new FlowUxFixture;
        $derived = $fixture->ensure($source, $candidate);
        $this->assertNotSame($source, $derived['base']);
        $this->assertSame('selected candidate', File::get($derived['base'].'/node_modules/@particle-academy/fancy-auto-common/index.mjs'));
        $this->assertSame('resolved axios peer', File::get($derived['base'].'/node_modules/axios/index.js'));
        $this->assertSame($before, hash_file('sha256', $source.'/node_modules/@particle-academy/fancy-auto-common/index.mjs'));
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $lock = json_decode(File::get($derived['base'].'/'.$file), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($candidate['integrity'], $lock['packages']['node_modules/@particle-academy/fancy-auto-common']['integrity']);
            $this->assertSame('1.0.0', $lock['packages']['node_modules/axios']['version']);
        }
        $job = $fixture->job($derived);
        $this->assertSame($candidate['commit'], $job['packages']['@particle-academy/fancy-auto-common']['reference']);
        $this->assertSame(hash('sha256', 'selected candidate'), $job['packages']['@particle-academy/fancy-auto-common']['files']['index.mjs']);
        $this->assertSame($derived, $fixture->ensure($source, $candidate));
    }

    public function test_a_changed_derived_candidate_is_refused_before_any_native_control(): void
    {
        [$source, $candidate] = $this->fixture();
        $fixture = new FlowUxFixture;
        $derived = $fixture->ensure($source, $candidate);
        File::put($derived['base'].'/node_modules/@particle-academy/fancy-auto-common/index.mjs', 'released version at the same number');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('bytes');
        $fixture->job($derived);
    }

    public function test_missing_or_changed_packed_candidates_never_fall_back_to_the_release(): void
    {
        [$source, $candidate] = $this->fixture();
        File::put($candidate['tarball'], 'changed tarball');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('integrity');
        (new FlowUxFixture)->ensure($source, $candidate);
    }

    public function test_import_only_or_wrong_source_evidence_is_refused_when_credit_is_assembled(): void
    {
        [$source, $candidate] = $this->fixture();
        $fixture = new FlowUxFixture;
        $derived = $fixture->ensure($source, $candidate);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('execution');
        $fixture->usage($derived, ['ok' => true, 'measurement' => ['schema' => 'flow-ux-execution-v1', 'phase' => 'after-imports', 'packages' => []]]);
    }

    public function test_a_missing_digest_cannot_turn_an_unlisted_parent_file_into_execution_credit(): void
    {
        [$source, $candidate] = $this->fixture();
        $fixture = new FlowUxFixture;
        $derived = $fixture->ensure($source, $candidate);
        // Non-secret canary outside either selected package, in this unit's own root.
        File::put($derived['base'].'/node_modules/@particle-academy/foreign.mjs', 'export function foreign() {}');
        // Capture a structurally valid fixture including the unrelated canary.
        $derived['runtime_sha256'] = (new \ReflectionMethod(FlowUxFixture::class, 'fingerprint'))->invoke($fixture, $derived['base']);
        $job = $fixture->job($derived);
        $packages = [];
        foreach ($job['packages'] as $name => $entry) {
            $packages[] = ['name' => $name, 'version' => $entry['version'], 'reference' => $entry['reference'],
                'functions' => [['file' => '../foreign.mjs', 'name' => 'foreign', 'count' => 1, 'start' => 0, 'end' => 6]]];
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid selected-byte');
        $fixture->usage($derived, ['ok' => true, 'measurement' => ['schema' => 'flow-ux-execution-v1', 'phase' => 'after-imports', 'packages' => $packages]]);
    }

    private function fixture(): array
    {
        $source = $this->root.'/source';
        foreach (['@particle-academy/fancy-flow' => '1.0.0', '@particle-academy/fancy-auto-common' => '0.2.0', 'axios' => '1.0.0'] as $name => $version) {
            File::ensureDirectoryExists($source.'/node_modules/'.$name);
            File::put($source.'/node_modules/'.$name.'/package.json', json_encode(['name' => $name, 'version' => $version, 'type' => 'module'], JSON_THROW_ON_ERROR));
        }
        File::put($source.'/package.json', '{"private":true,"type":"module"}');
        File::put($source.'/node_modules/@particle-academy/fancy-flow/index.mjs', 'resolved flow');
        File::put($source.'/node_modules/@particle-academy/fancy-auto-common/index.mjs', 'prior release');
        File::put($source.'/node_modules/axios/index.js', 'resolved axios peer');
        $lock = ['lockfileVersion' => 3, 'packages' => [
            'node_modules/@particle-academy/fancy-flow' => ['version' => '1.0.0'],
            'node_modules/@particle-academy/fancy-auto-common' => ['version' => '0.2.0', 'integrity' => 'release-integrity'],
            'node_modules/axios' => ['version' => '1.0.0'],
        ]];
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            File::put($source.'/'.$file, json_encode($lock, JSON_THROW_ON_ERROR));
        }
        $tarball = $this->root.'/auto-common.tar';
        $archive = new PharData($tarball);
        $archive->addFromString('package/package.json', json_encode(['name' => '@particle-academy/fancy-auto-common', 'version' => '0.2.1', 'type' => 'module'], JSON_THROW_ON_ERROR));
        $archive->addFromString('package/index.mjs', 'selected candidate');
        unset($archive);

        return [$source, ['name' => '@particle-academy/fancy-auto-common', 'version' => '0.2.1', 'commit' => str_repeat('a', 40),
            'tarball' => $tarball, 'integrity' => 'sha512-'.base64_encode(hash_file('sha512', $tarball, true))]];
    }
}
