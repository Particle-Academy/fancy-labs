<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

/** Protocol fake only. Native source/template checks live in test_candidate_source_367.py. */
final class PythonSourceFixture
{
    public static function response(PendingProcess $process): mixed
    {
        $command = (array) $process->command;
        foreach ($command as $index => $part) {
            if (! str_ends_with(str_replace('\\', '/', (string) $part), '/lanes/python/verify_candidate_source.py')) {
                continue;
            }
            [$action, $environment, $repo, $name, $commit] = array_slice($command, $index + 1, 5);
            if ($action === 'prepare') {
                return Process::result(json_encode(['schema' => 'flabs.python-source-plan.v2', 'environment' => $environment,
                    'repo' => $repo, 'name' => $name, 'commit' => $commit, 'tree' => ['src/fixture.py' => str_repeat('a', 40)],
                    'points' => [], 'launchers' => [], 'pip_version' => 'fixture', 'source_date_epoch' => '315532800']));
            }

            return Process::result(json_encode(['schema' => 'flabs.python-source.v2', 'repo' => $repo, 'name' => $name, 'commit' => $commit,
                'files' => [['installed' => 'fixture.py', 'git_path' => 'src/fixture.py', 'git_blob' => str_repeat('a', 40), 'sha256' => str_repeat('a', 64)]],
                'launchers' => [], 'bytecode_files' => 0, 'pip_version' => 'fixture']));
        }

        return null;
    }
}
