<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\ChartMail\ChartMailBrief;
use App\Lab\ChartMail\ChartMailHost;
use App\Lab\ChartMail\ChartMailRunner;
use App\Lab\ChartMail\ChartMailUsage;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Records\ArtifactDirectory;
use App\Lab\Records\CliSurfaces;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

final class ChartMailLaneTest extends TestCase
{
    use RefreshDatabase;

    public function test_chart_mail_is_a_draft_free_reference_covering_only_the_two_packages(): void
    {
        $test = (new LabTests)->findBySlug(ChartMailBrief::SLUG);
        $this->assertNotNull($test);
        $this->assertSame(['sites', 'chart-mail', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertSame([['php', 'reference', null, ChartMailRunner::REFERENCE]], array_map(static fn ($l): array => [$l['runtime'], $l['builder'], $l['model'], $l['reference']], $lanes));
        $this->assertSame([], BenchmarkCandidates::declared(ChartMailRunner::KIND));
        foreach (['fancy-cms', 'fine-print'] as $repo) {
            $this->assertTrue((new CoverageApplicability)->assess($repo, $test, $lanes)['can_load'], $repo);
        }
        $this->assertFalse((new CoverageApplicability)->assess('fancy-template', $test, $lanes)['can_load']);
        $before = DB::table('lab_tests')->count();
        (require database_path('migrations/2026_12_29_003000_add_chart_mail_reference.php'))->up();
        $this->assertSame($before, DB::table('lab_tests')->count());
        $lane = $lanes[0];
        $this->assertSame([], LaneCatalog::errors($lane, $test));
        foreach ([['kind' => 'page'], ['slug' => 'other']] as $change) {
            $this->assertNotEmpty(LaneCatalog::errors($lane, array_replace($test, $change)));
        }
        foreach ([['runtime' => 'node'], ['builder' => 'model', 'model' => 'claude-sonnet-5'], ['reference' => 'kit-v1']] as $change) {
            $this->assertNotEmpty(LaneCatalog::errors(array_replace($lane, $change), $test));
        }
    }

    public function test_the_host_manifest_pins_releases_and_selected_package_bytes_without_scripts(): void
    {
        $plain = ChartMailHost::manifest([]);
        $this->assertSame('0.13.0', $plain['require']['particle-academy/fancy-cms']);
        $this->assertSame('0.10.0', $plain['require']['particle-academy/fine-print']);
        $record = ['name' => 'particle-academy/fancy-cms', 'commit' => str_repeat('a', 40), 'version' => '0.13.1', 'path' => '/fixture/selected'];
        $manifest = ChartMailHost::manifest(['fancy-cms' => $record], ['fancy-cms' => ['name' => $record['name'], 'require' => ['php' => '^8.4']]]);
        $this->assertSame($record['commit'], $manifest['repositories'][0]['package']['dist']['reference']);
        $this->assertSame('>=0.13.0 <2.0', $manifest['require'][$record['name']]);
        $this->assertSame(false, $manifest['config']['allow-plugins']);
        $this->expectException(RuntimeException::class);
        ChartMailHost::manifest(['fancy-cms' => array_replace($record, ['version' => '0.12.0'])], ['fancy-cms' => ['name' => $record['name']]]);
    }

    public function test_absent_or_failed_capture_cannot_earn_coverage(): void
    {
        $used = new ReflectionMethod(RunLaneJob::class, 'used');
        $this->assertSame([], $used->invoke(new RunLaneJob(0), ['instrument' => ChartMailRunner::KIND], ['structural' => ['outcome' => 'fail']]));
        $bad = $used->invoke(new RunLaneJob(0), ['instrument' => ChartMailRunner::KIND], ['structural' => ['outcome' => 'pass']]);
        $this->assertArrayHasKey('error', $bad);
        $this->expectException(RuntimeException::class);
        ChartMailUsage::collect(['project_dir' => '/fixture/absent']);
    }

    public function test_png_and_sent_mail_are_classified_read_only_artifacts(): void
    {
        $headers = ArtifactDirectory::headers('images/chart.png');
        $this->assertSame('image/png', $headers['Content-Type']);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame('chart-image', CliSurfaces::classify('kit-run', 'images/chart.png')['type'] ?? null);
        $this->assertNotNull(CliSurfaces::classify('kit-run', 'mail/chart.eml'));
    }

    public function test_the_native_php_identity_is_bound_to_its_command_and_nonce_not_a_windows_shell_pid(): void
    {
        $text = "Worker output\n@chart-mail ".json_encode(['phase' => 'work', 'nonce' => 'fixture-nonce', 'pid' => 202])."\n";
        $this->assertSame(202, ChartMailRunner::identity($text, 'work', 'fixture-nonce'));
        $this->expectException(RuntimeException::class);
        ChartMailRunner::identity($text, 'work', 'different-run');
    }
}
