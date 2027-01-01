<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Test fixtures only: prove actual descendants gone before deleting Git metadata. */
final class CertifyWorkerCleanup
{
    /** @param list<Process> $workers */
    public static function stop(string $root, array $workers): array
    {
        $root = self::privateRoot($root);
        File::put($root.'/cancel', 'cancel');
        File::put($root.'/release', 'go');
        $wrappers = array_values(array_filter(array_map(static fn (Process $p): ?int => $p->getPid(), $workers)));
        if (DIRECTORY_SEPARATOR === '\\') {
            $command = ['powershell.exe', '-NoProfile', '-NonInteractive', '-WindowStyle', 'Hidden',
                '-ExecutionPolicy', 'Bypass', '-File', __DIR__.'/reap-certify-workers.ps1',
                '-Root', $root, '-PestParent', (string) getmypid(), '-Wrappers', implode(',', $wrappers)];
            // The script has its own ten-second deadline. Leave room for a cold
            // PowerShell start, so its refusal report arrives before this limit.
            $process = new Process($command, base_path(), timeout: 20);
            $process->run();
            $report = json_decode(trim($process->getOutput()), true);
            if (! $process->isSuccessful() || ! is_array($report) || ($report['safe_to_delete'] ?? false) !== true
                || ($report['remaining'] ?? null) !== []) {
                throw new RuntimeException('Certificate fixture descendants were not reaped; retain '.$root.'. '.$process->getErrorOutput());
            }

            return $report;
        }

        return self::stopUnix($root, $workers);
    }

    private static function privateRoot(string $root): string
    {
        $testing = realpath(storage_path('framework/testing'));
        $real = realpath($root);
        if (getenv('APP_ENV') !== 'testing' || $testing === false || $real === false
            || ! str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $testing).'/')
            || preg_match('/^(?:lab-certificates-[a-f0-9]{8}|certify-cleanup-[a-f0-9]{12})$/D', basename($real)) !== 1) {
            throw new RuntimeException('Only a specific private certificate test fixture may be reaped.');
        }

        return str_replace('\\', '/', $real);
    }

    private static function stopUnix(string $root, array $workers): array
    {
        $deadline = microtime(true) + 10;
        $seen = [];
        $empty = 0;
        do {
            // Poll in the owning PHP process so proc_get_status can reap its
            // exited direct children. A separate ps/kill loop cannot reap a
            // zombie belonging to this parent, and kill cannot stop it again.
            $wrappers = [];
            foreach ($workers as $worker) {
                if ($worker->isRunning() && ($id = $worker->getPid()) !== null) {
                    $wrappers[] = $id;
                }
            }
            $snapshot = new Process(['ps', '-eo', 'pid=,ppid=,args='], timeout: 2);
            $snapshot->mustRun();
            $rows = [];
            foreach (preg_split('/\R/', trim($snapshot->getOutput())) ?: [] as $line) {
                $parts = preg_split('/\s+/', trim($line), 3);
                if (count($parts) === 3 && ctype_digit($parts[0]) && ctype_digit($parts[1])) {
                    $rows[(int) $parts[0]] = ['pid' => (int) $parts[0], 'parent' => (int) $parts[1],
                        'name' => basename(explode(' ', $parts[2])[0]), 'command' => $parts[2]];
                }
            }
            $owned = [];
            foreach ($rows as $id => $row) {
                if ($id !== getmypid() && (str_contains($row['command'], $root)
                    || (in_array($id, $wrappers, true) && $row['parent'] === getmypid()))) {
                    $owned[$id] = $row;
                }
            }
            do {
                $changed = false;
                foreach ($rows as $id => $row) {
                    if ($id !== getmypid() && ! isset($owned[$id]) && isset($owned[$row['parent']])) {
                        $owned[$id] = $row;
                        $changed = true;
                    }
                }
            } while ($changed);
            if ($owned === []) {
                if (++$empty >= 2) {
                    return ['safe_to_delete' => true, 'seen' => array_values($seen), 'remaining' => []];
                }
            } else {
                $empty = 0;
                foreach ($owned as $id => $row) {
                    $seen[$id] = array_diff_key($row, ['command' => true]);
                    // A PID can be recycled after the snapshot. Check both
                    // ownership fields again before signalling on Unix too.
                    $check = new Process(['ps', '-p', (string) $id, '-o', 'pid=,ppid=,args='], timeout: 2);
                    $check->run();
                    $current = preg_split('/\s+/', trim($check->getOutput()), 3);
                    if ($check->isSuccessful() && count($current) === 3
                        && (int) $current[0] === $id && (int) $current[1] === $row['parent']
                        && $current[2] === $row['command']) {
                        (new Process(['kill', '-KILL', (string) $id], timeout: 2))->run();
                    }
                }
            }
            usleep(100000);
        } while (microtime(true) < $deadline);

        $remaining = array_map(static fn (array $row): array => array_diff_key($row, ['command' => true]), array_values($owned));
        throw new RuntimeException('Certificate fixture descendants remain; retain '.$root.'. '.json_encode($remaining, JSON_THROW_ON_ERROR));
    }
}
