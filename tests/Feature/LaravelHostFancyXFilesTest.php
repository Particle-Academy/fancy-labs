<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\LaravelHost\LaravelHostBriefs;
use App\Lab\LaravelHost\LaravelHostPackages;
use App\Lab\LaravelHost\LaravelHostScenarios;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class LaravelHostFancyXFilesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_addition_migration_requests_approval_once_on_an_existing_ledger(): void
    {
        $tests = new LabTests;
        $existing = $tests->findBySlug('fancy-x-files-host-v1');
        $this->assertNotNull($existing);
        $tests->delete((int) $existing['id']);
        $before = DB::table('lab_tests')->count();
        $spend = DB::table('spend_ledger')->count();
        $migration = require database_path('migrations/2026_12_21_000300_add_xfiles_php_http_test.php');
        $migration->up();
        $test = $tests->findBySlug('fancy-x-files-host-v1');
        $this->assertNotNull($test);
        $this->assertSame('awaiting_approval', $test['status']);
        $this->assertSame($before + 1, DB::table('lab_tests')->count());
        $migration->up();
        $this->assertSame($before + 1, DB::table('lab_tests')->count());
        $this->assertSame($spend, DB::table('spend_ledger')->count());
        $this->assertSame(['fancy-x-files-v1'], DB::table('lab_test_lanes')->where('test_id', $test['id'])->pluck('reference')->all());
    }

    public function test_the_router_normalizes_front_controller_metadata_for_an_existing_static_file(): void
    {
        $root = storage_path('framework/testing/xfiles-router-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($root);
        File::put($root.'/index.php', '<?php echo json_encode(array_intersect_key($_SERVER,array_flip(["SCRIPT_FILENAME","SCRIPT_NAME","PHP_SELF","REQUEST_URI"])));');
        try {
            $program = '$_SERVER["SCRIPT_FILENAME"]="/robots.txt";$_SERVER["SCRIPT_NAME"]="/robots.txt";$_SERVER["PHP_SELF"]="/robots.txt";$_SERVER["REQUEST_URI"]="/robots.txt?proof=1";require '.var_export(LaravelHostPackages::laneDir('fancy-x-files').'/router.php', true).';';
            $process = new Process([PHP_BINARY, '-r', $program], $root, KitProcessEnv::make(':memory:'), timeout: 30);
            $process->mustRun();
            $server = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('/index.php', $server['SCRIPT_NAME']);
            $this->assertSame('/index.php', $server['PHP_SELF']);
            $this->assertSame(str_replace('\\', '/', $root).'/index.php', str_replace('\\', '/', $server['SCRIPT_FILENAME']));
            $this->assertSame('/robots.txt?proof=1', $server['REQUEST_URI']);
        } finally {
            (new SafePaths(dirname($root)))->delete($root);
        }
    }

    public function test_the_http_server_uses_the_committed_lane_router_so_static_robots_cannot_pass_as_package_output(): void
    {
        $this->assertTrue(method_exists(LaravelHostScenarios::class, 'router'), 'A real capture currently serves the starter static robots file instead of the selected package.');
        $this->assertSame(LaravelHostPackages::laneDir('fancy-x-files').'/router.php', LaravelHostScenarios::router('fancy-x-files', '/private/host'));
        $this->assertSame('/private/host/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php', LaravelHostScenarios::router('fancy-live', '/private/host'));
    }

    public function test_x_files_has_an_installable_real_laravel_host_reference(): void
    {
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-x-files'], LaravelHostPackages::find('fancy-x-files'));
        $this->assertSame('fancy-x-files', LaravelHostPackages::forReference('fancy-x-files-v1'));
        $this->assertSame('fancy-x-files', LaravelHostPackages::forSlug('fancy-x-files-host-v1'));
    }

    public function test_x_files_commits_a_real_http_fixture_and_fail_closed_security_scenarios(): void
    {
        $this->assertNotNull(LaravelHostPackages::find('fancy-x-files'), 'The security release needs an executable candidate host.');
        $doc = LaravelHostScenarios::load('fancy-x-files');
        foreach (['robots', 'protected-paths', 'security', 'llms', 'sitemap', 'line-breaks', 'hostile-matcher'] as $step) {
            $this->assertArrayHasKey($step, $doc['steps']);
        }
        foreach (['drive.php', 'live.php', 'router.php', 'host/app/Providers/LabXFilesProvider.php', 'host/database/seeders/LiveServeSeeder.php'] as $file) {
            $this->assertFileExists(LaravelHostPackages::laneDir('fancy-x-files').'/'.$file);
        }
        $this->assertSame('/__lab/well-known', $doc['visible']['path']);
        $this->assertNotEmpty($doc['live']['newline_fields']);
        $this->assertNotEmpty($doc['live']['policies']);
    }

    public function test_x_files_brief_names_http_provenance_and_both_security_regressions(): void
    {
        $briefs = array_column(LaravelHostBriefs::all(), null, 'slug');
        $this->assertArrayHasKey('fancy-x-files-host-v1', $briefs);
        $brief = $briefs['fancy-x-files-host-v1'];
        $this->assertSame('fancy-x-files', $brief['repo']);
        foreach (['HTTP', 'line-break', 'hostile', 'candidate'] as $term) {
            $this->assertStringContainsString($term, $brief['structural']);
        }
    }
}
