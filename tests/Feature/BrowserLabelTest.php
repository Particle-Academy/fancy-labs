<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\KitSite\BrowserLabel;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * A run record names the browser that ran it. That name used to be typed into
 * five runners as "playwright-1.62.1", so the day the sidecar moved, every run
 * would have been stamped with a version that no longer ran it. The label is
 * read from the Playwright the lab actually imports.
 */
final class BrowserLabelTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/flabs-browser-label-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir.'/node_modules/playwright');
        file_put_contents($this->dir.'/node_modules/playwright/index.mjs', '');
        config(['lab.kit_site.channel' => '', 'lab.kit_site.playwright' => $this->dir.'/node_modules/playwright/index.mjs']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_the_label_carries_the_version_of_the_playwright_the_lab_imports(): void
    {
        file_put_contents($this->dir.'/node_modules/playwright/package.json', json_encode(['name' => 'playwright', 'version' => '9.8.7']));

        $this->assertSame('playwright-9.8.7 chromium_headless_shell', BrowserLabel::current());
    }

    public function test_a_named_channel_wins(): void
    {
        config(['lab.kit_site.channel' => 'chrome']);

        $this->assertSame('chrome', BrowserLabel::current());
    }

    public function test_an_unreadable_version_says_so_rather_than_guessing(): void
    {
        $this->assertSame('playwright-unknown chromium_headless_shell', BrowserLabel::current());
    }

    public function test_no_runner_types_a_playwright_version(): void
    {
        $hits = [];
        foreach (File::allFiles(app_path()) as $file) {
            if (preg_match('/playwright-\d+\.\d+/', (string) file_get_contents($file->getPathname())) === 1) {
                $hits[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $hits, 'Read the version with BrowserLabel::current(); a typed one goes stale on the next bump.');
    }
}
