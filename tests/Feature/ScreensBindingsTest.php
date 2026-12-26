<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\RunLog;
use App\Lab\Screens\ScreensBriefs;
use App\Lab\Screens\ScreensRunner;
use App\Lab\Sites\SiteLabRunner;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Verdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;
use Throwable;

final class ScreensBindingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_actual_lane_job_dispatches_screens_and_persists_its_measured_result(): void
    {
        Queue::fake();
        config(['flabs.report_lab_errors' => false]);
        $tests = new LabTests;
        $row = $tests->findBySlug(ScreensBriefs::SLUG);
        $row = $tests->approveAsAgent($row['id'], 'agent:unit-dispatch', 'Unit dispatch only; no official execution.');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => ScreensRunner::REFERENCE]], reviewPolicy: 'checks');
        $used = ['repo' => 'fancy-screens', 'name' => '@particle-academy/fancy-screens', 'ecosystem' => 'npm', 'version' => '0.0.0-fixture', 'reference' => str_repeat('a', 40)];
        $report = new KitSiteReport(LabTest::fromRow($row), Verdict::pass('Unit dispatch sentinel'),
            ['used_packages' => [$used], 'cost_usd' => 0], ['instrument' => ScreensRunner::KIND], ScreensRunner::KIND);
        $runner = new class($report) extends ScreensRunner
        {
            public int $calls = 0;

            public function __construct(private readonly KitSiteReport $report) {}

            public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
            {
                $this->calls++;

                return $this->report;
            }
        };
        $this->app->instance(ScreensRunner::class, $runner);
        $this->app->bind(SiteLabRunner::class, static fn () => throw new RuntimeException('The model fallback must not be resolved.'));
        $error = null;
        try {
            (new RunLaneJob($run['lanes'][0]['id']))->handle();
        } catch (Throwable $failure) {
            $error = $failure->getMessage();
        }
        self::assertNull($error, 'Screens dispatch failed: '.($error ?? ''));
        self::assertSame(1, $runner->calls);
        $lane = DB::table('lab_lanes')->find($run['lanes'][0]['id']);
        self::assertSame('clean', $lane->status);
        self::assertSame([$used], json_decode($lane->used, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('screens', json_decode($lane->report, true, flags: JSON_THROW_ON_ERROR)['kind']);
    }

    public function test_screens_does_not_credit_the_shared_prism_browser_that_an_ordinary_page_uses(): void
    {
        $root = storage_path('framework/testing/screens-used-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($root.'/vendor/composer');
        File::put($root.'/vendor/composer/installed.json', json_encode(['packages' => [[
            'name' => 'particle-academy/prism-browser', 'version' => '0.0.0-fixture', 'source' => ['reference' => str_repeat('b', 40)], 'require' => [],
        ]]], JSON_THROW_ON_ERROR));
        try {
            self::assertSame([], UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'screens'], $root));
            $page = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'page'], $root);
            self::assertSame(['prism-browser'], array_column($page, 'repo'));
            self::assertSame(str_repeat('b', 40), $page[0]['reference']);
        } finally {
            File::deleteDirectory($root);
        }
    }
}
