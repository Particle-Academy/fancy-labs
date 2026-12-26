<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\FunLab\FunLabRunner;
use App\Lab\Lanes\ProcessDocRuntime;
use Illuminate\Support\Facades\File;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The twin drivers (lanes/fun-lab/quest.mjs, quest.py) run the candidates'
 * code, which the lab did not write. They must not inherit the queue worker's
 * environment: a provider key or a token there would be readable by any code
 * in a candidate. Found by fancy-slave's review of 8bea073, where the Node and
 * Python drives passed a null env (Symfony Process: inherit everything) while
 * the PHP drive used KitProcessEnv.
 *
 * Driven through the runner's real `drive()`, with a probe in each language
 * that reports what it can see, so the test is about the process the lab
 * spawns rather than about a helper.
 */
final class FunLabTwinEnvTest extends TestCase
{
    private const SECRETS = ['ANTHROPIC_API_KEY' => 'sk-ant-must-not-leak', 'GITHUB_TOKEN' => 'ghp_must_not_leak', 'LAB_CERT_SECRET_KEY' => 'ed25519-must-not-leak'];

    /** @var array<string, array{0: string|false, 1: bool, 2: mixed, 3: bool, 4: mixed}> */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::SECRETS as $name => $value) {
            $this->saved[$name] = [getenv($name), array_key_exists($name, $_ENV), $_ENV[$name] ?? null,
                array_key_exists($name, $_SERVER), $_SERVER[$name] ?? null];
            putenv("{$name}={$value}");
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }

    /**
     * Put back EXACTLY what was there. This used to UNSET the names, which
     * removed phpunit.xml's forced blanks: Dotenv then filled ANTHROPIC_API_KEY
     * and LAB_CERT_SECRET_KEY from the real .env on every later app boot
     * (2026-11-17). An empty value stops Dotenv; an absent one invites it.
     */
    protected function tearDown(): void
    {
        foreach ($this->saved as $name => [$process, $hadEnv, $env, $hadServer, $server]) {
            $process === false ? putenv($name) : putenv("{$name}={$process}");
            if ($hadEnv) {
                $_ENV[$name] = $env;
            } else {
                unset($_ENV[$name]);
            }
            if ($hadServer) {
                $_SERVER[$name] = $server;
            } else {
                unset($_SERVER[$name]);
            }
        }
        parent::tearDown();
    }

    public function test_the_node_twin_process_sees_no_worker_secret(): void
    {
        $dir = $this->tempDir();
        File::put($dir.'/probe.mjs', <<<'JS'
            import { writeFileSync } from "node:fs";
            const names = ["ANTHROPIC_API_KEY", "GITHUB_TOKEN", "LAB_CERT_SECRET_KEY"];
            const seen = Object.fromEntries(names.map((n) => [n, process.env[n] ?? null]));
            writeFileSync(process.argv[3], JSON.stringify({ observations: { seen, path: Boolean(process.env.PATH) }, errors: [] }));
            JS);

        $out = $this->drive($dir, [(string) config('lab.lanes.node'), $dir.'/probe.mjs']);

        $this->assertSame(array_fill_keys(array_keys(self::SECRETS), null), $out['observations']['seen']);
        $this->assertTrue($out['observations']['path'], 'the scrubbed env keeps PATH, or nothing could run');
    }

    public function test_the_python_twin_process_sees_no_worker_secret(): void
    {
        $python = ProcessDocRuntime::venvPython((string) config('lab.lanes.python_venv'));
        if (! is_file($python)) {
            $python = (string) config('lab.lanes.python');
        }
        $dir = $this->tempDir();
        File::put($dir.'/probe.py', <<<'PY'
            import json, os, sys
            names = ["ANTHROPIC_API_KEY", "GITHUB_TOKEN", "LAB_CERT_SECRET_KEY"]
            seen = {n: os.environ.get(n) for n in names}
            open(sys.argv[2], "w").write(json.dumps({"observations": {"seen": seen, "path": bool(os.environ.get("PATH"))}, "errors": []}))
            PY);

        $out = $this->drive($dir, [$python, '-I', $dir.'/probe.py']);

        $this->assertSame(array_fill_keys(array_keys(self::SECRETS), null), $out['observations']['seen']);
        $this->assertTrue($out['observations']['path']);
    }

    /**
     * The runner's own drive(), as driveNode and drivePython call it: no env of
     * their own.
     *
     * @param  list<string>  $command
     * @return array<string,mixed>
     */
    private function drive(string $dir, array $command): array
    {
        $drive = new ReflectionMethod(FunLabRunner::class, 'drive');

        $out = $drive->invoke(new FunLabRunner, $dir, 'job.json', 'result.json', 'driver.log', [], $command, $dir, null);
        $this->assertSame([], $out['errors'] ?? [], (string) @file_get_contents($dir.'/driver.log'));

        return $out;
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/fun-lab-env-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
