<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Lanes\ProcessDocRuntime;
use App\Lab\Lanes\RuntimeExecutors;
use App\Lab\Tests\TestSpec;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

/**
 * Install what the non-PHP lanes run on, then say which lanes this machine can
 * execute.
 *
 * The Node lane needs nothing beyond `npm install`: its writers are ordinary
 * dependencies of this app. The Python lane needs a virtualenv with the pinned
 * Python ports, because a lane that ran whatever `pip` last installed globally
 * would report verdicts about versions nobody chose.
 */
final class LanesInstall extends Command
{
    protected $signature = 'lab:lanes-install';

    protected $description = 'Create the Python lanes virtualenv, build the Rust lane runner, and report which lanes can run';

    public function handle(): int
    {
        $venv = (string) config('lab.lanes.python_venv');

        if (! is_file(ProcessDocRuntime::venvPython($venv))) {
            $this->info("Creating the lanes virtualenv at {$venv}");
            $made = Process::timeout(300)->run([(string) config('lab.lanes.python'), '-m', 'venv', $venv]);

            if (! $made->successful()) {
                $this->error('Could not create the virtualenv: '.$made->errorOutput());

                return self::FAILURE;
            }
        }

        // Resolved AFTER the venv exists: the layout (Scripts\python.exe or
        // bin/python) is read off disk, so asking before creation picks the
        // wrong one on Windows.
        $python = ProcessDocRuntime::venvPython($venv);

        $this->info('Installing lanes/python/requirements.txt');
        $pip = Process::timeout(600)->run([$python, '-m', 'pip', 'install', '--disable-pip-version-check', '-r', base_path('lanes/python/requirements.txt')]);

        if (! $pip->successful()) {
            $this->error('pip failed: '.$pip->errorOutput());

            return self::FAILURE;
        }

        // The sidecar-auth fixture's frameworks (FastAPI, Starlette: the
        // framework carve-out, see README.md). Never a lab dependency.
        $this->info('Installing lanes/sidecar/python/requirements.txt');
        $pip = Process::timeout(600)->run([$python, '-m', 'pip', 'install', '--disable-pip-version-check', '-r', base_path('lanes/sidecar/python/requirements.txt')]);

        if (! $pip->successful()) {
            $this->error('pip failed: '.$pip->errorOutput());

            return self::FAILURE;
        }

        // The Rust lane runner. Not fatal: a machine without cargo keeps its
        // other lanes, and every Rust lane is refused by name until it builds.
        $this->info('Building the Rust lane runner (lanes/rust)');
        $cargo = Process::timeout(1800)->path(base_path('lanes/rust'))->run([
            (string) config('lab.lanes.cargo'), 'build', '--release', '--target-dir', (string) config('lab.lanes.rust_target'),
        ]);

        if (! $cargo->successful()) {
            $this->warn('The Rust lane runner did not build, so Rust lanes stay refused: '.mb_substr(trim($cargo->errorOutput()), -600));
        }

        RuntimeExecutors::forget();
        $executors = new RuntimeExecutors;

        foreach ([TestSpec::LAB_DOCUMENTS, TestSpec::LAB_FLOW] as $lab) {
            foreach (['php', 'node', 'python', 'rust'] as $runtime) {
                $why = $executors->refusal($lab, $runtime);
                $this->line(sprintf('  %-9s %-7s %s', $lab, $runtime, $why === null ? 'can run' : 'refused: '.$why));
            }
        }

        return self::SUCCESS;
    }
}
