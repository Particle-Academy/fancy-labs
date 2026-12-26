<?php

declare(strict_types=1);

namespace App\Lab\LanguageTwins;

use App\Lab\GitAdapter\GitAdapterCertificate;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The Git host a `git-<host>` family talks to: the git-adapter benchmark's fake
 * provider (lanes/git-adapter/fake-provider.mjs) on loopback, answering from
 * lanes/language-twins/<family>/host.json, over TLS with a certificate made for
 * this run. No real host is contacted, and the credential is a made-up text.
 *
 * host.json holds what the host answers and nothing about what a package should
 * make of it, so a driver that names a scenario still does not see its result.
 */
final class TwinGitHost
{
    private readonly Process $process;

    private readonly int $control;

    private readonly string $token;

    public function __construct(private readonly string $family, private readonly string $runDir)
    {
        File::ensureDirectoryExists($runDir.'/tls');
        GitAdapterCertificate::make($runDir.'/tls');
        $host = TwinCases::dir($family).'/host.json';
        $this->token = json_decode((string) file_get_contents($host), true, 512, JSON_THROW_ON_ERROR)['token'];
        File::put($runDir.'/twins-host-job.json', json_encode(['scenarios' => $host, 'cert' => $runDir.'/tls/cert.pem', 'key' => $runDir.'/tls/key.pem',
            'events' => $runDir.'/twins-host-requests.log', 'elsewhere' => true], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->process = new Process([(string) config('lab.lanes.node'), base_path('lanes/git-adapter/fake-provider.mjs'), $runDir.'/twins-host-job.json'],
            base_path(), KitProcessEnv::make($runDir.'/unused.sqlite'), null, null);
        try {
            $this->control = $this->start();
        } catch (Throwable $e) {
            $this->remove();
            throw $e;
        }
    }

    /** @return array<string,string> */
    public function paths(string $runtime): array
    {
        return ['control' => 'http://127.0.0.1:'.$this->control, 'provider' => TwinPackages::GIT_HOSTS[$this->family], 'runtime' => $runtime,
            'token' => $this->token, 'certificate' => $this->runDir.'/tls/cert.pem'];
    }

    public function remove(): void
    {
        if ($this->process->isRunning()) {
            $this->process->stop(3);
        }
        File::put($this->runDir.'/twins-host.log', $this->process->isStarted() ? $this->process->getOutput().$this->process->getErrorOutput() : '');
    }

    private function start(): int
    {
        $this->process->start();
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            if (preg_match('/\{"listening":\d+,"control":(\d+)\}/', $this->process->getOutput(), $m) === 1) {
                return (int) $m[1];
            }
            if (! $this->process->isRunning()) {
                break;
            }
            usleep(50_000);
        }

        throw new RuntimeException('The fake Git host did not start listening: '.substr($this->process->getErrorOutput(), -1500));
    }
}
