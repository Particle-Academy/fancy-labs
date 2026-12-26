<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\KitSite\KitProcessEnv;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * KitProcessEnv strips the worker's environment from the processes a lane
 * spawns, keeping only what a process needs to run at all. Where Genie keeps
 * its browsers is one of those things.
 *
 * Found 2026-11-18 by pixel-badge-v1's first live run (run 1081): the lab's
 * Playwright 1.65.1 finds Genie's browsers only through PLAYWRIGHT_BROWSERS_PATH,
 * and a driver spawned with KitProcessEnv (the pixel and sign drivers) lost it,
 * so Chromium "did not exist". Drivers spawned with the worker's whole
 * environment (cowork, passkeys) kept launching, which hid it.
 *
 * Driven through a real child process, so the test is about what a spawned
 * process can see rather than about the array.
 */
final class KitProcessEnvTest extends TestCase
{
    private const VARS = [
        'PLAYWRIGHT_BROWSERS_PATH' => 'C:/fixture/toolchain/playwright/browsers',
        'ANTHROPIC_API_KEY' => 'sk-ant-must-not-leak',
        'GITHUB_TOKEN' => 'ghp_must_not_leak',
    ];

    /** @var array<string, array{0: string|false, 1: bool, 2: mixed, 3: bool, 4: mixed}> */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::VARS as $name => $value) {
            $this->saved[$name] = [getenv($name), array_key_exists($name, $_ENV), $_ENV[$name] ?? null,
                array_key_exists($name, $_SERVER), $_SERVER[$name] ?? null];
            putenv("{$name}={$value}");
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => [$env, $inEnv, $envValue, $inServer, $serverValue]) {
            $env === false ? putenv($name) : putenv("{$name}={$env}");
            if ($inEnv) {
                $_ENV[$name] = $envValue;
            } else {
                unset($_ENV[$name]);
            }
            if ($inServer) {
                $_SERVER[$name] = $serverValue;
            } else {
                unset($_SERVER[$name]);
            }
        }
        parent::tearDown();
    }

    public function test_a_spawned_process_sees_where_the_browsers_are_and_no_secret(): void
    {
        $probe = new Process([PHP_BINARY, '-r', 'echo json_encode(["browsers" => getenv("PLAYWRIGHT_BROWSERS_PATH"), "anthropic" => getenv("ANTHROPIC_API_KEY"), "github" => getenv("GITHUB_TOKEN")]);'],
            null, KitProcessEnv::make(storage_path('framework/testing/unused.sqlite')));
        $probe->mustRun();
        $seen = json_decode($probe->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('C:/fixture/toolchain/playwright/browsers', $seen['browsers'], 'a lane\'s browser driver must find Genie\'s browsers');
        $this->assertFalse($seen['anthropic'], 'a provider key must never reach a spawned process');
        $this->assertFalse($seen['github'], 'a token must never reach a spawned process');
    }
}
