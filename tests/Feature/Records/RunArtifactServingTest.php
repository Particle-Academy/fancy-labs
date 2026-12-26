<?php

declare(strict_types=1);

namespace Tests\Feature\Records;

use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSiteCollector;
use Tests\TestCase;

/**
 * A kit lane's run directory and a scoring point's artifacts, served by the
 * lab read-only. The run page reads them as JSON; each file is reachable only
 * by the exact path the listing classified, so no request can name a file
 * outside the directory (or an unregistered one inside it).
 */
final class RunArtifactServingTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/flabs-records-'.bin2hex(random_bytes(4));
        config(['lab.kit_site.root' => $this->root.'/kit-site', 'judging.artifacts_root' => $this->root.'/judging']);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function kitLane(): int
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('saas-landing-kit-v1');
        $lane = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'kit-v1']], reviewPolicy: 'checks')['lanes'][0]['id'];

        DB::table('lab_lanes')->where('id', $lane)->update([
            'status' => 'failed',
            'report' => json_encode(['kind' => 'kit-site', 'acceptance' => [['id' => 'fact:/:1', 'type' => 'fact', 'pass' => false, 'detail' => 'missing']],
                'failures' => [['check' => 'contrast', 'page' => '/', 'width' => 375, 'detail' => 'contrast 4.39:1']], 'host' => ['key' => 'abc123def456', 'starter_commit' => str_repeat('a', 40), 'built_at' => '2026-11-12T00:00:00Z']]),
            'used' => json_encode([['repo' => 'react-fancy', 'name' => '@particle-academy/react-fancy', 'ecosystem' => 'npm', 'version' => '6.19.1', 'reference' => str_repeat('b', 40)]]),
        ]);

        $dir = $this->root.'/kit-site/runs/lane-'.$lane;
        foreach ([375, 768, 1280] as $w) {
            File::ensureDirectoryExists($dir.'/screenshots');
            File::put($dir."/screenshots/home-{$w}.png", "\x89PNG fake {$w}");
        }
        File::put($dir.'/inspect-result.json', json_encode(['pages' => [['route' => '/', 'width' => 375, 'checks' => [
            'axe' => ['serious' => [['id' => 'label-content-name-mismatch', 'impact' => 'serious', 'help' => 'Name must match', 'nodes' => [['target' => ['button'], 'summary' => 'x']]]], 'other' => []],
            'contrast' => ['violations' => [['id' => 'color-contrast', 'impact' => 'serious', 'help' => 'Contrast', 'nodes' => [['target' => '.muted', 'summary' => '4.39']]]]],
            'keyboard' => ['tabbable' => 5, 'reached' => 4], 'console' => ['errors' => ['boom'], 'pageErrors' => []], 'ssr' => ['status' => 200], 'render' => ['status' => 200, 'overflow' => false],
        ]]]]));
        File::put($dir.'/inspect.log', 'inspector log');
        File::put($dir.'/lighthouse.json', '{}');
        File::ensureDirectoryExists($dir.'/storage/framework/cache');
        File::put($dir.'/storage/framework/cache/x', 'scratch');
        // A secret beside the run directory: what a traversal would be after.
        File::put($this->root.'/kit-site/runs/secret.txt', 'SECRET');
        File::put($this->root.'/kit-site/candidates.json', '{"secret":true}');

        return $lane;
    }

    public function test_a_kit_lane_lists_its_screenshots_checks_and_files(): void
    {
        $lane = $this->kitLane();

        $json = $this->getJson("/lab/lanes/{$lane}/artifacts")->assertOk()
            ->assertJsonPath('kind', 'kit-site')
            ->assertJsonCount(3, 'screenshots')
            ->assertJsonPath('screenshots.0.width', 375)
            ->assertJsonPath('pages.0.axe_serious.0.id', 'label-content-name-mismatch')
            ->assertJsonPath('pages.0.contrast.0.nodes.0.target', '.muted')
            ->assertJsonPath('pages.0.console_errors', 1)
            ->assertJsonPath('used.0.reference', str_repeat('b', 40))
            ->assertJsonPath('failures.0.check', 'contrast')
            ->assertJsonPath('unclassified', ['lighthouse.json'])
            ->assertJsonPath('scratch', 1)
            ->json();

        $this->get($json['screenshots'][2]['url'])->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame("\x89PNG fake 1280", $this->get("/lab/lanes/{$lane}/artifacts/file?f=screenshots/home-1280.png")->streamedContent());
        $this->assertStringContainsString('inspector log', $this->get("/lab/lanes/{$lane}/artifacts/file?f=inspect.log")->streamedContent());
    }

    public function test_path_traversal_and_unregistered_files_are_404(): void
    {
        $lane = $this->kitLane();

        foreach ([
            '../secret.txt',
            '../../candidates.json',
            'screenshots/../../secret.txt',
            'screenshots/../inspect.log',
            '..\\secret.txt',
            '%2e%2e/secret.txt',
            $this->root.'/kit-site/runs/secret.txt',
            'C:/fixture/outside.ini',
            '/etc/passwd',
            'lighthouse.json',
            'storage/framework/cache/x',
            'screenshots',
            '',
        ] as $attempt) {
            $this->get("/lab/lanes/{$lane}/artifacts/file?f=".rawurlencode($attempt))->assertNotFound();
        }
        $this->get("/lab/lanes/{$lane}/artifacts/file?f[]=inspect.log")->assertNotFound();
        $this->get("/lab/lanes/{$lane}/artifacts/file")->assertNotFound();
    }

    public function test_an_unknown_or_non_kit_lane_has_no_artifacts(): void
    {
        $this->getJson('/lab/lanes/999999/artifacts')->assertNotFound();
        $this->get('/lab/lanes/999999/artifacts/file?f=inspect.log')->assertNotFound();
    }

    public function test_a_scoring_point_serves_its_html_read_only_and_nothing_else(): void
    {
        $point = (new ScoringPoints(new FakeSiteCollector))->create('saas-landing-kit-v1', KitReferenceSites::site(KitBriefs::find('saas-landing-kit-v1')), ['kind' => 'reference']);
        $dir = (string) DB::table('judging_points')->where('id', $point['id'])->value('artifact_dir');
        File::ensureDirectoryExists($dir.'/html');
        File::put($dir.'/html/home.html', '<html><script>alert(1)</script></html>');
        File::put($dir.'/html/home.ssr.html', '<html>ssr</html>');
        File::put(dirname($dir).'/secret.txt', 'SECRET');

        $response = $this->get("/lab/judging/points/{$point['id']}/file?f=html/home.html")->assertOk();
        $this->assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'), 'collected HTML must not run');
        $this->assertStringContainsString("default-src 'none'", (string) $response->headers->get('Content-Security-Policy'));
        $this->get("/lab/judging/points/{$point['id']}/file?f=html/home.ssr.html")->assertOk();

        foreach (['../secret.txt', 'html/../../secret.txt', 'html/../gates.json/../../secret.txt'] as $attempt) {
            $this->get("/lab/judging/points/{$point['id']}/file?f=".rawurlencode($attempt))->assertNotFound();
        }
        $this->get('/lab/judging/points/999999/file?f=gates.json')->assertNotFound();
    }
}
