<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Certify\CertificateGit;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * A local bare repository standing in for Particle-Academy/lab-certificates,
 * so certificate tests push for real without ever reaching GitHub.
 */
final class LabCertificateRemote
{
    public readonly string $bare;

    public readonly string $clone;

    public function __construct(public readonly string $root)
    {
        $this->bare = $root.'/remote.git';
        $this->clone = $root.'/clone';
        $seed = $root.'/seed';

        File::ensureDirectoryExists($root);
        (new CertificateGit($this->bare, bare: true))->initialise(self::execute(...));
        $this->checkout($seed);
        File::put($seed.'/public-key.ed25519', "test\n");
        self::git($seed, ['add', 'public-key.ed25519']);
        self::git($seed, ['-c', 'user.name=fixture', '-c', 'user.email=fixture@example.test', 'commit', '-q', '-m', 'seed']);
        self::git($seed, ['push', '-q', 'origin', 'HEAD:main']);
        File::deleteDirectory($seed);

        config([
            'lab.certify.path' => $this->clone,
            'lab.certify.remote' => $this->bare,
            'lab.certify.author_name' => 'flabs test',
            'lab.certify.author_email' => 'flabs-test@example.test',
        ]);
    }

    /** The certificate as the REMOTE holds it, or null. */
    public function published(string $package, string $version): ?array
    {
        $show = $this->bareRun(['show', "main:{$package}/{$version}.json"]);

        return $show->successful() ? json_decode($show->output(), true) : null;
    }

    /** Any JSON file as the REMOTE holds it (e.g. `<package>/exempt.json`), or null. */
    public function publishedFile(string $relative): ?array
    {
        $show = $this->bareRun(['show', "main:{$relative}"]);

        return $show->successful() ? json_decode($show->output(), true) : null;
    }

    /** Commit a file straight to the remote, bypassing the lab (a forgery). */
    public function pushFile(string $relative, string $content): void
    {
        $work = $this->root.'/push-'.bin2hex(random_bytes(3));
        $this->checkout($work);
        File::ensureDirectoryExists(dirname($work.'/'.$relative));
        File::put($work.'/'.$relative, $content);
        self::git($work, ['add', '--', $relative]);
        self::git($work, ['-c', 'user.name=forger', '-c', 'user.email=forger@example.test', 'commit', '-q', '-m', 'forge']);
        self::git($work, ['push', '-q', 'origin', 'HEAD:main']);
    }

    /** Make every later push to the remote fail. */
    public function rejectPushes(): void
    {
        File::put($this->bare.'/hooks/pre-receive', "#!/bin/sh\necho 'rejected by test' >&2\nexit 1\n");
        @chmod($this->bare.'/hooks/pre-receive', 0755);
    }

    public function count(): int
    {
        return (int) trim($this->bareRun(['rev-list', '--count', 'main'])->output());
    }

    public function bareTarget(): CertificateGit
    {
        return new CertificateGit($this->bare, bare: true);
    }

    public function checkout(string $work): void
    {
        $git = new CertificateGit($work);
        $git->cloneFrom($this->bare, self::execute(...));
        $remote = Process::path($work)->env($git->environment())->run($git->command(['rev-parse', '--verify', 'origin/main']));
        if ($remote->successful()) {
            self::git($work, ['checkout', '--quiet', '-B', 'main', 'origin/main']);
        }
    }

    private function bareRun(array $arguments): ProcessResult
    {
        $git = $this->bareTarget();

        return Process::path($git->root())->env($git->environment())->run($git->command($arguments));
    }

    public function remove(): void
    {
        if (! is_dir($this->root)) {
            return;
        }

        // git writes its objects read-only, which Windows will not unlink.
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            @chmod($item->getPathname(), 0777);
        }

        File::deleteDirectory($this->root);
    }

    /** @param list<string> $args */
    private static function git(string $cwd, array $args): void
    {
        $git = new CertificateGit($cwd);
        self::execute($git->command($args), $git->root(), $git->environment());
    }

    private static function execute(array $command, string $cwd, array $environment): string
    {
        $result = Process::path($cwd)->env($environment)->run($command);
        if (! $result->successful()) {
            throw new RuntimeException('Private fixture Git failed: '.$result->errorOutput());
        }

        return $result->output();
    }
}
