<?php

declare(strict_types=1);

namespace App\Lab\Cowork;

use App\Lab\Certify\CertificateGit;
use App\Lab\Certify\SourceGit;
use App\Lab\Certify\UsedPackages;
use App\Lab\Gc\LabGc;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The cowork lane's socket server when it is fancy-sockets, run from a GIT
 * COMMIT, so a certificate names the exact code it ran.
 *
 * `lab.cowork.sockets.server` picks it: `genie` explicitly selects Genie's
 * WebSockets service; the default `fancy-sockets` builds
 * Particle-Academy/fancy-sockets at `lab.cowork.sockets.commit` into
 * `<cowork root>/sockets/<commit>` once, then each run starts its own process
 * on a free loopback port with one app whose id, key and secret are made for
 * that run and never written to the job, a log or a result.
 *
 * fancy-sockets stamps a presence whisper's sender, so on it presence routes
 * `direct` (whispers); on Genie's Sockudo it must go through the server.
 */
class SocketServer
{
    public const GENIE = 'genie';

    public const FANCY_SOCKETS = 'fancy-sockets';

    public const REPO = 'fancy-sockets';

    public const NAME = '@particle-academy/fancy-sockets';

    private ?Process $process = null;

    public function __construct(
        private readonly string $mode,
        private readonly string $commit,
        private readonly string $root,
    ) {
        if (! in_array($mode, [self::GENIE, self::FANCY_SOCKETS], true)) {
            throw new RuntimeException("lab.cowork.sockets.server must be `genie` or `fancy-sockets`, not `{$mode}`.");
        }
        if ($mode === self::FANCY_SOCKETS && preg_match('/^[0-9a-f]{40}$/', $commit) !== 1) {
            throw new RuntimeException('lab.cowork.sockets.commit must be a full 40-character commit sha.');
        }
    }

    public static function fromConfig(): self
    {
        return new self(
            (string) config('lab.cowork.sockets.server', self::FANCY_SOCKETS),
            strtolower((string) config('lab.cowork.sockets.commit', '')),
            rtrim((string) config('lab.cowork.root'), '/\\').'/sockets',
        );
    }

    public function mode(): string
    {
        return $this->mode;
    }

    public function isOwn(): bool
    {
        return $this->mode === self::FANCY_SOCKETS;
    }

    /** `direct` on a server that stamps whisper senders, `server` otherwise. */
    public function presenceRouting(): string
    {
        return $this->isOwn() ? 'direct' : 'server';
    }

    public function dir(): string
    {
        return $this->root.'/'.$this->commit;
    }

    /**
     * The built tree at the commit, building it first when there is none.
     * `.built.json` is written LAST, so a half-built tree is never reused.
     *
     * @param  callable(string):void|null  $say
     */
    public function ensure(?callable $say = null): string
    {
        $dir = $this->dir();
        if (is_file($dir.'/.built.json') && is_file($dir.'/dist/cli.js')) {
            $this->assertAtCommit($dir);
            // lab:gc removes a tree unused for lab.gc.cache_idle_days.
            LabGc::touch($dir);

            return $dir;
        }
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($this->root);
        $say && $say("Building fancy-sockets at {$this->commit}");
        $git = (string) config('lab.cowork.sockets.git', 'git');
        $npm = (string) config('lab.kit_site.npm', 'npm');
        $target = new CertificateGit($dir, binary: $git);
        $target->cloneFrom('https://github.com/Particle-Academy/fancy-sockets.git', function (array $command, string $cwd, array $env): string {
            $this->run($command, $cwd, 'clone', $env);

            return '';
        });
        $this->run($target->command(['checkout', '--quiet', '--detach', $this->commit]), $target->root(), 'checkout', $target->environment());
        $this->assertAtCommit($dir);
        // A commit whose lockfile resolves a first-party dependency to a
        // pre-publish candidate (fancy-sockets' fancy-ws bridge) builds that
        // tarball first, verified against the lockfile's integrity.
        $this->run([$npm, 'run', '--if-present', 'candidates'], $dir, 'candidates');
        $this->run([$npm, 'ci', '--no-audit', '--no-fund'], $dir, 'npm ci');
        $this->run([$npm, 'exec', '--', 'tsup'], $dir, 'build');
        if (! is_file($dir.'/dist/cli.js')) {
            throw new RuntimeException('fancy-sockets built, but has no dist/cli.js.');
        }
        File::put($dir.'/.built.json', (string) json_encode(['commit' => $this->commit, 'built_at' => now()->toIso8601String()]));

        return $dir;
    }

    /**
     * Starts a server with one app made for this run and returns the
     * connection as REVERB_* (what the host and the driver already read).
     *
     * @return array<string, string>
     */
    public function start(string $runDir): array
    {
        $dir = $this->ensure();
        $id = 'lab-'.bin2hex(random_bytes(4));
        $key = 'key-'.bin2hex(random_bytes(8));
        $secret = bin2hex(random_bytes(24));
        // The app is handed over in a file, not argv (which any local process
        // can read), and the file is gone once the server has read it.
        $config = $runDir.'/.sockets-apps.json';
        File::put($config, (string) json_encode(['apps' => [['id' => $id, 'key' => $key, 'secret' => $secret, 'clientEvents' => true]]]));

        $this->process = new Process([(string) config('lab.lanes.node'), $dir.'/dist/cli.js', '--config', $config, '--port', '0', '--host', '127.0.0.1'], $dir, null, null, null);
        $this->process->start();
        $ready = null;
        $buffer = '';
        $deadline = microtime(true) + 30;
        try {
            while (microtime(true) < $deadline && $this->process->isRunning()) {
                $buffer .= $this->process->getIncrementalOutput();
                $nl = strpos($buffer, "\n");
                if ($nl !== false) {
                    $ready = json_decode(substr($buffer, 0, $nl), true);
                    break;
                }
                usleep(20_000);
            }
        } finally {
            File::delete($config);
        }
        if (! is_array($ready) || ($ready['ready'] ?? false) !== true || ! is_int($ready['port'] ?? null)) {
            $tail = substr($this->process->getErrorOutput(), -800);
            $this->stop($runDir);
            throw new RuntimeException('fancy-sockets did not start: '.$tail);
        }

        return [
            'REVERB_APP_ID' => $id,
            'REVERB_APP_KEY' => $key,
            'REVERB_APP_SECRET' => $secret,
            'REVERB_HOST' => '127.0.0.1',
            'REVERB_PORT' => (string) $ready['port'],
            'REVERB_SCHEME' => 'http',
        ];
    }

    /** Graceful stop (SIGTERM, then a kill); keeps what the server logged. */
    public function stop(string $runDir): void
    {
        if ($this->process === null) {
            return;
        }
        $this->process->stop(5);
        File::put($runDir.'/sockets.log', $this->process->getErrorOutput());
        $this->process = null;
    }

    /**
     * What the run used, credited only when the tree on disk IS the commit.
     *
     * @return array{repo:string, name:string, ecosystem:string, version:?string, reference:string}
     */
    public function used(): array
    {
        $dir = $this->dir();
        $this->assertAtCommit($dir);
        $package = json_decode((string) @file_get_contents($dir.'/package.json'), true);

        return ['repo' => self::REPO, 'name' => self::NAME, 'ecosystem' => 'npm', 'version' => is_array($package) ? ($package['version'] ?? null) : null, 'reference' => $this->commit];
    }

    /**
     * The first-party packages fancy-sockets runs on (fancy-ws, its framing),
     * credited the way every lane credits npm packages: UsedPackages, from the
     * tree's lockfile and node_modules. Its `dependencies` are imported
     * statically by dist/cli.js, so a server that started loaded every one.
     *
     * While fancy-ws is pre-publish, fancy-sockets' lockfile resolves it to a
     * tarball built from the commit in `fancy-ws-candidate.json`. That tarball's
     * build record becomes a `lab-candidates.json` entry, so the commit is
     * credited only when the locked integrity IS the built one, and a mismatch
     * fails closed exactly as any other lab candidate does.
     *
     * @return list<array{repo:string, name:string, ecosystem:string, version:?string, reference:?string}>
     */
    public function dependencies(): array
    {
        $dir = $this->dir();
        $this->assertAtCommit($dir);
        $package = json_decode((string) @file_get_contents($dir.'/package.json'), true);
        $names = array_values(array_filter(
            array_keys(is_array($package['dependencies'] ?? null) ? $package['dependencies'] : []),
            static fn (string $name): bool => str_starts_with($name, '@particle-academy/'),
        ));
        if ($names === []) {
            return [];
        }

        $records = [];
        $pinned = json_decode((string) @file_get_contents($dir.'/fancy-ws-candidate.json'), true);
        if (is_array($pinned)) {
            $built = json_decode((string) @file_get_contents($dir.'/.fancy-ws-candidate/built.json'), true);
            if (! is_array($built) || strtolower((string) ($built['commit'] ?? '')) !== strtolower((string) ($pinned['commit'] ?? ''))) {
                throw new RuntimeException('fancy-sockets pins a fancy-ws candidate, but its tree holds no build record for that commit. The run would measure code the record does not describe.');
            }
            $records[] = ['name' => (string) $pinned['package'], 'commit' => strtolower((string) $built['commit']), 'integrity' => (string) ($built['integrity'] ?? '')];
        }
        File::put($dir.'/lab-candidates.json', (string) json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        return UsedPackages::projectUsage($dir, $names)['used'];
    }

    private function assertAtCommit(string $dir): void
    {
        $git = new SourceGit($dir, (string) config('lab.cowork.sockets.git', 'git'));
        $head = new Process($git->command(['rev-parse', 'HEAD']), $git->root(), $git->environment());
        $head->run();
        $dirty = new Process($git->command(['status', '--porcelain', '--untracked-files=no']), $git->root(), $git->environment());
        $dirty->run();
        if (trim($head->getOutput()) !== $this->commit || trim($dirty->getOutput()) !== '') {
            throw new RuntimeException("The fancy-sockets tree at {$dir} is not a clean checkout of {$this->commit}. The run would measure code the record does not describe.");
        }
    }

    /** @param  list<string>  $command */
    private function run(array $command, string $cwd, string $step, array $environment = []): void
    {
        $process = new Process($command, $cwd, $environment, null, 900);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException("Building fancy-sockets failed at {$step}: ".substr($process->getErrorOutput().$process->getOutput(), -800));
        }
    }
}
