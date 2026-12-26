<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Console\ServeCommand;
use Tests\TestCase;

/**
 * A page served by `php artisan serve` can start the processes the lab needs.
 *
 * flabs.gen is `php artisan serve`, and Laravel starts the PHP server it serves
 * from with ONLY the environment variables on `ServeCommand::$passthroughVariables`.
 * On Windows that strips TEMP and TMP, so `sys_get_temp_dir()` resolves to
 * the operating-system directory, and Symfony Process -- which buffers a child's
 * output through files there -- fails with "a temporary file could not be opened". It strips
 * APPDATA and USERPROFILE too, and `gh` keeps its login under them.
 *
 * So the one-click [0L] report filed nothing from the page, while the same call
 * worked from the CLI and from the queue worker, which keep the whole
 * environment. The lanes had already met this and stepped around it in
 * `LaneProcess`. This fixes it where it starts.
 */
final class ServedPagesKeepTheUsersEnvironmentTest extends TestCase
{
    public function test_the_served_council_keeps_its_runtime_inbox_environment(): void
    {
        foreach (['GENIE_INBOX_URL', 'GENIE_INBOX_TOKEN', 'COUNCIL_NOTIFY_GENIE', 'COUNCIL_NOTIFY_TO'] as $variable) {
            $this->assertContains($variable, ServeCommand::$passthroughVariables);
        }
    }

    public function test_the_served_app_keeps_the_temp_directory_and_the_users_profile(): void
    {
        foreach (['TEMP', 'TMP', 'APPDATA', 'LOCALAPPDATA', 'USERPROFILE', 'HOME'] as $variable) {
            $this->assertContains($variable, ServeCommand::$passthroughVariables, "{$variable} is stripped from the pages flabs.gen serves.");
        }
    }
}
