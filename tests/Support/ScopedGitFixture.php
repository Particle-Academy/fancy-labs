<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Certify\CertificateGit;
use Illuminate\Contracts\Process\ProcessResult as ResultContract;
use Illuminate\Process\PendingProcess;
use Illuminate\Process\ProcessResult;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Real local metadata; candidate contents and tool results remain fixture data. */
final class ScopedGitFixture
{
    public static function bootstrap(PendingProcess $pending): ?ResultContract
    {
        $command = (array) $pending->command;
        if (strtolower(pathinfo((string) ($command[0] ?? ''), PATHINFO_FILENAME)) !== 'git') {
            return null;
        }
        $root = realpath((string) $pending->path);
        // Tests can deliberately replace Laravel's application base to prove
        // fixture isolation. The owning checkout is the immutable anchor.
        $testing = realpath(dirname(__DIR__, 2).'/storage/framework/testing');
        $normalise = static fn (string $value): string => str_replace('\\', '/', $value);
        if (getenv('APP_ENV') !== 'testing' || $root === false || $testing === false || ! str_starts_with($normalise($root), $normalise($testing).'/')) {
            throw new RuntimeException('Only private testing metadata may be initialized by a Git fixture.');
        }
        $root = $normalise($root);
        $work = self::option($command, '--work-tree=');
        $metadata = self::option($command, '--git-dir=');
        if ($work !== $root || ! in_array($metadata, [$root, $root.'/.git'], true)
            || ($pending->environment['GIT_CEILING_DIRECTORIES'] ?? null) !== dirname($root)
            || ($pending->environment['GIT_DIR'] ?? null) !== false
            || ($pending->environment['GIT_WORK_TREE'] ?? null) !== false) {
            throw new RuntimeException('A fixture Git call must keep the real private target and isolated context.');
        }
        $repository = new CertificateGit($root, bare: $metadata === $root, binary: $command[0]);
        $operation = CertifyWorkerProtocol::gitOperation($command);
        $index = array_search($operation, $command, true);
        $arguments = array_slice($command, $index);
        $expected = match (true) {
            $operation === 'init' => $repository->initialiseCommand(),
            $operation === 'checkout' && in_array('core.symlinks=false', $command, true) => $repository->checkoutWithLinksAsFiles((string) end($arguments)),
            default => $repository->command($arguments),
        };
        if ($command !== $expected) {
            throw new RuntimeException('Unexpected private fixture Git arguments.');
        }
        if (! in_array($operation, ['init', 'config', 'remote'], true)) {
            return null;
        }
        if ($operation === 'remote' && (count($arguments) !== 5 || array_slice($arguments, 0, 4) !== ['remote', 'add', '--', 'origin'])) {
            throw new RuntimeException('A fixture cannot invoke a remote transport operation.');
        }
        // These operations are local only. In particular, a fixture never
        // invokes a network fetch or candidate checkout through this helper.
        $process = new Process($command, $root, $pending->environment, timeout: 15);
        $process->run();

        return new ProcessResult($process);
    }

    private static function option(array $command, string $prefix): ?string
    {
        foreach ($command as $argument) {
            if (str_starts_with($argument, $prefix)) {
                return substr($argument, strlen($prefix));
            }
        }

        return null;
    }
}
