<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * `App\Lab\Outcome` resolves without anything else loaded first.
 *
 * The enum was declared inside `Verdict.php`, so PSR-4 could not find it on its
 * own: `App\Lab\Outcome` maps to `app/Lab/Outcome.php`, which did not exist.
 * Every production path happened to construct a `Verdict` first, so it worked by
 * accident of load order, and the first caller to reach `Outcome::Unknown`
 * earlier died with `Class "App\Lab\Outcome" not found`.
 *
 * ## Why this runs in a SUBPROCESS
 *
 * PHPUnit runs the whole suite in one process. By the time this test ran, some
 * earlier test would almost certainly have loaded `Verdict.php` — and with it the
 * enum — so an in-process assertion passes whether or not the defect is present.
 * That is exactly the load-order luck that hid the bug in production. A fresh
 * process with nothing loaded is the only honest check.
 */
final class OutcomeAutoloadsOnItsOwnTest extends TestCase
{
    public function test_outcome_resolves_in_a_process_that_never_loaded_verdict(): void
    {
        $root = dirname(__DIR__, 2);

        $script = <<<'PHP'
        require $argv[1].'/vendor/autoload.php';
        if (class_exists(\App\Lab\Verdict::class, false)) {
            fwrite(STDERR, "Verdict was already loaded; this check proves nothing\n");
            exit(2);
        }
        echo \App\Lab\Outcome::Unknown->value;
        PHP;

        $php = (new PhpExecutableFinder)->find(false) ?: 'php';
        $process = new Process([$php, '-r', $script, $root]);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), 'Outcome did not autoload on its own: '.$process->getErrorOutput());
        $this->assertSame('unknown', trim($process->getOutput()));
    }
}
