<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteServer;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * A kit host process never inherits the lab's database or keys, and a run's
 * servers never outlive a run whose owner died.
 */
final class KitSiteServerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/kit-servers-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->root.'/servers');
        config(['lab.kit_site.root' => $this->root]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_the_servers_of_a_run_whose_owner_died_are_reaped_and_a_live_ones_kept(): void
    {
        // A pid far above anything Windows or Linux hands out is dead.
        File::put($this->root.'/servers/dead.json', json_encode(['owner' => 999999999, 'pids' => [0]]));
        File::put($this->root.'/servers/live.json', json_encode(['owner' => getmypid(), 'pids' => [0]]));

        $this->assertSame(1, KitSiteServer::reapOrphans());
        $this->assertFileDoesNotExist($this->root.'/servers/dead.json');
        $this->assertFileExists($this->root.'/servers/live.json');
    }

    public function test_a_host_process_is_forced_onto_its_own_sqlite_and_never_inherits_the_labs_settings(): void
    {
        putenv('APP_KEY=base64:the-labs-own-key');
        putenv('DB_CONNECTION=pgsql');
        $_ENV['MAIL_MAILER'] = 'smtp';

        try {
            $env = KitProcessEnv::make('/run/site.sqlite', ['DB_CONNECTION' => 'pgsql', 'KIT_SITE_DATA' => '/run']);
        } finally {
            putenv('APP_KEY');
            putenv('DB_CONNECTION');
            unset($_ENV['MAIL_MAILER']);
        }

        $this->assertFalse($env['APP_KEY'], 'the lab\'s key is unset, not passed on');
        $this->assertSame('sqlite', $env['DB_CONNECTION'], 'forced last: even a caller cannot move it');
        $this->assertSame('/run/site.sqlite', $env['DB_DATABASE']);
        $this->assertSame('', $env['DB_URL']);
        $this->assertSame('array', $env['MAIL_MAILER']);
        $this->assertSame('/run', $env['KIT_SITE_DATA']);
        $this->assertNotFalse($env['PATH'] ?? $env['Path'] ?? false, 'the machine PATH is kept');
    }
}
