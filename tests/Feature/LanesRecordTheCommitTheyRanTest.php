<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\UsedPackages;
use App\Lab\Docs\Stack;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\PhpDocRuntime;
use App\Lab\Lanes\PhpFlowRuntime;
use App\Lab\Lanes\ProcessFlowRuntime;
use App\Lab\Lanes\RuntimeExecutors;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use Composer\InstalledVersions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\LabCertificateRemote;
use Tests\TestCase;

/**
 * A lane records the COMMIT of the package it ran, not only its version.
 *
 * Before 2026-11-10 a lane recorded a version string and nothing else (sites
 * lanes excepted), so no run could say which commit it judged, and a
 * certificate that names a commit had nothing to be checked against. The
 * version alone cannot do it: a pre-release commit installed from git reads as
 * `dev-main`, and two commits can carry the same version.
 */
final class LanesRecordTheCommitTheyRanTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_documents_stack_records_the_writer_commit(): void
    {
        $stack = Stack::capture('workbook');

        $this->assertSame(InstalledVersions::getReference('particle-academy/holy-sheet'), $stack['writer']['reference']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', (string) $stack['writer']['reference']);
    }

    public function test_the_php_runtimes_report_their_package_commit(): void
    {
        $this->assertSame(InstalledVersions::getReference('particle-academy/dark-slide'), (new PhpDocRuntime)->package('deck')['reference']);
        $this->assertSame(InstalledVersions::getReference('particle-academy/fancy-flow-php'), (new PhpFlowRuntime)->package()['reference']);
    }

    public function test_a_settled_documents_lane_carries_the_commit_and_can_be_certified_on_it(): void
    {
        Queue::fake();
        $store = new LabTests;
        $test = $store->findBySlug('quarterly-revenue-workbook');

        // Only this test is in holy-sheet's suite for the purpose of this case.
        DB::table('lab_tests')->where('lab', 'documents')->where('id', '!=', $test['id'])->update(['status' => LabTests::STATUS_SUPERSEDED]);

        $lanes = (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);
        $run = (new LabRuns)->runLane($lanes[0]['id']);
        (new RunLaneJob($run['lanes'][0]['id']))->handle();

        $lane = (new LabRuns)->find($run['id'])['lanes'][0];
        $commit = (string) InstalledVersions::getReference('particle-academy/holy-sheet');
        $this->assertSame($commit, $lane['stack']['writer']['reference']);

        if ($lane['status'] !== 'clean') {
            $this->markTestIncomplete('The premium reference did not settle clean here ('.$lane['status'].'), so the end-to-end certification cannot be shown.');
        }

        $pair = sodium_crypto_sign_keypair();
        $remote = new LabCertificateRemote(storage_path('framework/testing/lab-certificates-'.bin2hex(random_bytes(4))));
        config(['lab.certify.secret_key' => base64_encode(sodium_crypto_sign_secretkey($pair))]);

        try {
            $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.10.0', 'commit' => $commit])->assertSuccessful();
            $cert = $remote->published('holy-sheet', '2.10.0');
            $this->assertSame([['id' => $test['key'], 'result' => 'pass', 'run_id' => $run['id']]], $cert['tests']);
            $this->assertSame(0, $cert['paid_runs']);
        } finally {
            $remote->remove();
        }

        // What the lane used is derived, never typed: the writer, plus the
        // harness the rubric review ran through, plus that harness's closure.
        $used = array_column($lane['used'], 'reference', 'repo');
        $this->assertSame($commit, $used['holy-sheet']);
        $this->assertSame(InstalledVersions::getReference('particle-academy/prism-harness'), $used['prism-harness']);
        $this->assertSame(InstalledVersions::getReference('particle-academy/prism'), $used['prism']);
    }

    public function test_a_settled_flow_lane_carries_the_engine_and_tools_commits(): void
    {
        Queue::fake();
        $test = (new LabTests)->findBySlug('intake-triage');
        $lanes = (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'graph']]);
        $run = (new LabRuns)->runLane($lanes[0]['id']);
        (new RunLaneJob($run['lanes'][0]['id']))->handle();

        $stack = (new LabRuns)->find($run['id'])['lanes'][0]['stack'];

        $this->assertSame(InstalledVersions::getReference('particle-academy/fancy-flow-php'), $stack['engine']['reference']);
        $this->assertSame('particle-academy/fancy-flow-mcp', $stack['tools']['name']);
        $this->assertSame(InstalledVersions::getReference('particle-academy/fancy-flow-mcp'), $stack['tools']['reference']);

        // A reference graph is never BUILT, so the authoring tools and the
        // harness were not used, and the derived set must not claim them.
        $used = array_column((new LabRuns)->find($run['id'])['lanes'][0]['used'], 'reference', 'repo');
        $this->assertSame(InstalledVersions::getReference('particle-academy/fancy-flow-php'), $used['fancy-flow-php']);
        $this->assertArrayNotHasKey('used', $stack, 'used is its own column: the stack is an instrument identity');
        $this->assertArrayNotHasKey('fancy-flow-mcp', $used);
        $this->assertArrayNotHasKey('prism-harness', $used);
    }

    public function test_the_rust_lane_reports_the_commit_cargo_locked(): void
    {
        $binary = ProcessFlowRuntime::rustBinary();
        if (! is_file($binary)) {
            $this->markTestSkipped('The Rust lane is not built here.');
        }

        $answer = json_decode(Process::run([$binary, 'version'])->output(), true);
        // Version AND commit come from the lock: a literal version here went stale
        // the first time the pinned crate moved (0.1.0 -> 0.1.1).
        preg_match('/name = "fancy-flow"\nversion = "([^"]+)"\nsource = "[^"]+#([0-9a-f]{40})"/', str_replace("\r\n", "\n", (string) file_get_contents(base_path('lanes/rust/Cargo.lock'))), $lock);
        $this->assertCount(3, $lock, 'Cargo.lock no longer pins fancy-flow by git commit.');
        $m = [1 => $lock[2]];

        $this->assertSame('fancy-flow', $answer['name']);
        $this->assertSame($m[1], $answer['commit'], 'The lane must report the commit it was built against, from Cargo.lock.');
        $this->assertSame($m[1], RuntimeExecutors::flow('rust')->package()['reference']);
        $this->assertSame([['repo' => 'fancy-flow-rs', 'name' => 'fancy-flow', 'ecosystem' => 'crates', 'version' => $lock[1], 'reference' => $m[1]]],
            array_values(array_filter(UsedPackages::cargoClosure(base_path('lanes/rust/Cargo.lock'), ['fancy-flow']), fn (array $e): bool => $e['name'] === 'fancy-flow')));
    }

    public function test_the_node_document_lane_reports_a_commit_field(): void
    {
        $result = Process::path(base_path())->run([(string) config('lab.lanes.node'), 'lanes/node/doc-writer.mjs', 'workbook', 'version']);

        if (! $result->successful()) {
            $this->markTestSkipped('The node lane is not installed here: '.trim($result->errorOutput()));
        }

        $answer = json_decode($result->output(), true);
        $this->assertSame('@particle-academy/holy-sheet', $answer['name']);
        // A registry install has no commit to report; a git install does.
        $this->assertArrayHasKey('commit', $answer);
        $this->assertTrue($answer['commit'] === null || preg_match('/^[0-9a-f]{40}$/', $answer['commit']) === 1);
    }

    public function test_the_node_flow_lane_reports_a_commit_field(): void
    {
        $result = Process::path(base_path())->run([(string) config('lab.lanes.node'), 'lanes/node/flow-runner.mjs', 'version']);

        if (! $result->successful()) {
            $this->markTestSkipped('The node lane is not installed here: '.trim($result->errorOutput()));
        }

        $answer = json_decode($result->output(), true);
        $this->assertSame('@particle-academy/fancy-flow', $answer['name']);
        $this->assertArrayHasKey('commit', $answer);
    }
}
