<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CertifiedPackages;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\UsedPackages;
use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\LaneNpmRuntime;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Flow probes are identity only; document writer roots require a completed write. */
final class NodeVersionProbeCreditTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/node-probe-credit-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root.'/candidates/install/runtime');
        config(['lab.certify.candidates' => $this->root.'/state.json', 'lab.lanes.npm_candidates' => $this->root.'/candidates']);
    }

    protected function tearDown(): void
    {
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public function test_a_root_only_probe_without_a_completed_operation_earns_no_credit(): void
    {
        $base = $this->root.'/candidates/install/runtime';
        $name = '@particle-academy/fancy-flow';
        $auto = '@particle-academy/fancy-auto-common';
        foreach ([$name, $auto] as $package) {
            File::ensureDirectoryExists($base.'/node_modules/'.$package);
            File::put($base.'/node_modules/'.$package.'/package.json', json_encode(['name' => $package, 'version' => '1.0.0']));
            File::put($base.'/node_modules/'.$package.'/index.mjs', 'export const version = "1.0.0";');
        }
        $integrity = 'sha512-test-only';
        $lock = ['packages' => ['node_modules/'.$name => ['version' => '1.0.0', 'integrity' => $integrity, 'dependencies' => [$auto => '*']],
            'node_modules/'.$auto => ['version' => '1.0.0']]];
        File::put($base.'/package.json', '{"private":true,"type":"module"}');
        File::put($base.'/package-lock.json', json_encode($lock));
        File::put($base.'/node_modules/.package-lock.json', json_encode($lock));
        $entry = ['ecosystem' => 'npm', 'name' => $name, 'version' => '1.0.0', 'commit' => str_repeat('a', 40),
            'integrity' => $integrity, 'kind' => 'isolated-npm', 'path' => $this->root.'/candidates/install'];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($entry);
        File::put($this->root.'/state.json', json_encode(['fancy-flow' => $entry]));
        $script = $this->root.'/version.mjs';
        File::put($script, 'import {pathToFileURL} from "node:url"; const base=process.argv.find(x=>x.startsWith("--flabs-npm-base=")).split("=")[1]; console.log(JSON.stringify({name:'.json_encode($name).',version:"1.0.0",commit:"'.str_repeat('a', 40).'",loaded_file:pathToFileURL(base+"/node_modules/'.$name.'/index.mjs").href}));');
        $probe = (new LaneNpmRuntime('fancy-flow'))->package($script, ['version'], 'unit version probe');
        $this->assertSame($entry['commit'], $probe['reference'], 'Identity remains available for diagnostics.');
        $this->assertSame([$name], array_column($probe['used_packages'], 'name'), 'Only the verified root is eligible; never the dependency closure.');
        $this->assertSame('identity-only', $probe['provenance']);
        $this->assertSame([], UsedPackages::forLane('flow', 'node', 'reference', 'checks', ['engine' => $probe], $base));
        $this->assertSame([], UsedPackages::ofLane(['error' => 'measurement failed'], ['engine' => $probe], 'reference'), 'No legacy fallback may turn a new probe into credit.');
        $this->assertNull(CertifiedPackages::observedCommit(CertifiedPackages::find('fancy-flow'), 'node', 'reference', ['engine' => $probe]));
        File::put($this->root.'/state.json', '{}');
        $original = base_path();
        try {
            $this->app->setBasePath($base);
            $releaseProbe = (new LaneNpmRuntime('fancy-flow'))->package($script, ['version'], 'unit released version probe');
            $this->assertSame('identity-only', $releaseProbe['provenance']);
            $this->assertSame([], UsedPackages::forLane('flow', 'node', 'reference', 'checks', ['engine' => $releaseProbe], $base));
        } finally {
            $this->app->setBasePath($original);
        }
    }

    public function test_a_legacy_unmarked_observation_is_not_rewritten(): void
    {
        $old = ['name' => '@particle-academy/fancy-flow', 'version' => '0.85.0', 'reference' => str_repeat('a', 40)];
        $this->assertSame(str_repeat('a', 40), UsedPackages::ofLane(null, ['engine' => $old], 'reference')[0]['reference']);
        $this->assertSame(str_repeat('a', 40), CertifiedPackages::observedCommit(CertifiedPackages::find('fancy-flow'), 'node', 'reference', ['engine' => $old]));
    }
}
