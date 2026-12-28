<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Lanes\RustJsonHost;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use LogicException;

/** Fake Cargo only; native controls separately compile and execute real crates. */
final class RustHostFixture
{
    public static function engine(): array
    {
        preg_match('/name = "fancy-flow"\nversion = "([^"]+)"\nsource = "([^"]+)"/',
            str_replace("\r\n", "\n", File::get(base_path('lanes/rust/Cargo.lock'))), $engine);
        if (count($engine) !== 3) {
            throw new LogicException('The fixture needs the pinned flow engine.');
        }

        return ['version' => $engine[1], 'source' => $engine[2]];
    }

    public static function prepare(array $entry): array
    {
        Process::fake(static function (PendingProcess $process) use ($entry) {
            $command = (array) $process->command;
            $dir = (string) $process->path;
            if (in_array('update', $command, true)) {
                $lock = str_replace("\r\n", "\n", File::get($dir.'/Cargo.lock'));
                File::put($dir.'/Cargo.lock', preg_replace('/\[\[package\]\]\nname = "fancy-json"\n.*?(?=\[\[package\]\]|\z)/s',
                    "[[package]]\nname = \"fancy-json\"\nversion = \"".$entry['version']."\"\n\n", $lock));

                return Process::result('');
            }
            if (in_array('metadata', $command, true)) {
                $engine = self::engine();

                return Process::result(json_encode(['workspace_root' => $dir, 'packages' => [
                    ['id' => 'lane', 'name' => 'flabs-flow-lane', 'manifest_path' => $dir.'/Cargo.toml'],
                    ['id' => 'flow', 'name' => 'fancy-flow', ...$engine],
                    ['id' => 'json', 'name' => 'fancy-json', 'version' => $entry['version'], 'source' => null, 'manifest_path' => $entry['path'].'/Cargo.toml'],
                ], 'resolve' => ['root' => 'lane', 'nodes' => [
                    ['id' => 'lane', 'dependencies' => ['flow', 'json']],
                    ['id' => 'flow', 'dependencies' => ['json']],
                    ['id' => 'json', 'dependencies' => []],
                ]]], JSON_THROW_ON_ERROR));
            }
            if (in_array('build', $command, true)) {
                $target = $command[array_search('--target-dir', $command, true) + 1].'/release';
                File::ensureDirectoryExists($target);
                File::put($target.'/'.(PHP_OS_FAMILY === 'Windows' ? 'flabs-flow-lane.exe' : 'flabs-flow-lane'), 'fake compiled bytes '.$entry['commit']);

                return Process::result('');
            }
            throw new LogicException('Unexpected command in the fake Cargo fixture.');
        });
        $entry['runtime'] = RustJsonHost::prepare($entry);
        Process::swap((new Factory)->fake()->preventStrayProcesses());

        return $entry;
    }
}
