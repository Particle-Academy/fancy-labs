<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use App\Lab\Tests\TestSpec;
use FancyCms\Document\Reducer;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Which runtimes this machine can actually execute a lane on — checked, not
 * assumed.
 *
 * A runtime is runnable when its executor answers: the Node script reports its
 * package version, the Python venv imports its ports. Anything short of an answer
 * is a refusal naming what is missing, and a lane is refused at launch rather
 * than failing late and reading as a verdict.
 *
 * Answers are cached for a minute. A test's page asks on every view, and spawning
 * two interpreters per page load on a single-worker host would make the page the
 * slow part of the lab.
 */
final class RuntimeExecutors
{
    private const CACHE_KEY = 'flabs:lanes:executors';

    /**
     * Why a runtime cannot run a lab's lanes here, or null when it can.
     *
     * For a Flow lane, `$requiredKinds` are the kinds the test says its graph
     * must use. An engine with no executor for one of them cannot run that test
     * on any graph, so the lane is refused at launch, by name, rather than
     * reported unjudged after a model has been paid to build it.
     *
     * @param  list<string>  $requiredKinds
     */
    public function refusal(string $lab, string $runtime, array $requiredKinds = []): ?string
    {
        if ($lab === TestSpec::LAB_SITES) {
            // Every op goes through fancy-cms's reducer. Without it the agent
            // could be paid to build a page the lab cannot apply, and the lane
            // would read as a builder failure.
            return class_exists(Reducer::class)
                ? null
                : 'particle-academy/fancy-cms 0.4 or later (the PHP page reducer) is not installed.';
        }

        if ($runtime === 'php') {
            return null;
        }

        $why = Cache::remember(
            self::CACHE_KEY.':'.$lab.':'.$runtime,
            60,
            fn (): string => ($lab === TestSpec::LAB_FLOW ? $this->probeFlow($runtime) : $this->probeDocuments($runtime)) ?? '',
        ) ?: null;

        if ($why !== null || $lab !== TestSpec::LAB_FLOW || $requiredKinds === []) {
            return $why;
        }

        $executable = Cache::remember(
            self::CACHE_KEY.':kinds:'.$runtime,
            60,
            static fn (): array => self::flow($runtime)->executableKinds() ?? [],
        );

        $missing = array_values(array_diff($requiredKinds, $executable));

        return $missing === []
            ? null
            : "the {$runtime} engine has no executor for ".implode(', ', $missing).'.';
    }

    /** Forget cached answers, after an install. */
    public static function forget(): void
    {
        foreach ([TestSpec::LAB_DOCUMENTS, TestSpec::LAB_FLOW] as $lab) {
            foreach (['node', 'python', 'rust'] as $runtime) {
                Cache::forget(self::CACHE_KEY.':'.$lab.':'.$runtime);
                Cache::forget(self::CACHE_KEY.':kinds:'.$runtime);
            }
        }
    }

    /** The Documents runtime a lane names. */
    public static function documents(string $runtime): DocRuntime
    {
        return match ($runtime) {
            'php' => new PhpDocRuntime,
            'node' => ProcessDocRuntime::node(),
            'python' => ProcessDocRuntime::python(),
            default => throw new \InvalidArgumentException("There is no {$runtime} runtime for the documents lab."),
        };
    }

    /** The engine a Flow lane names. */
    public static function flow(string $runtime): FlowRuntime
    {
        return match ($runtime) {
            'php' => new PhpFlowRuntime,
            'node' => ProcessFlowRuntime::node(),
            'python' => ProcessFlowRuntime::python(),
            'rust' => ProcessFlowRuntime::rust(),
            default => throw new \InvalidArgumentException("There is no {$runtime} engine for the flow lab."),
        };
    }

    private function probeFlow(string $runtime): ?string
    {
        if ($runtime === 'python' && ! is_file(ProcessDocRuntime::venvPython((string) config('lab.lanes.python_venv')))) {
            return 'the Python lanes virtualenv is not installed. Run `php artisan lab:lanes-install`.';
        }

        try {
            if ($runtime === 'rust' && ! is_file(ProcessFlowRuntime::rustBinary())) {
                return 'the Rust lane runner is not built. Run `php artisan lab:lanes-install` (it needs cargo).';
            }
            if (self::flow($runtime)->package()['version'] === null) {
                return "the {$runtime} flow engine did not report a version.";
            }
        } catch (Throwable $e) {
            return mb_substr($e->getMessage(), 0, 300);
        }

        return null;
    }

    private function probeDocuments(string $runtime): ?string
    {
        if ($runtime === 'rust') {
            return 'There is no Rust port of the document writers.';
        }

        if ($runtime === 'python' && ! is_file(ProcessDocRuntime::venvPython((string) config('lab.lanes.python_venv')))) {
            return 'the Python lanes virtualenv is not installed. Run `php artisan lab:lanes-install`.';
        }

        try {
            $executor = self::documents($runtime);

            foreach (['workbook', 'deck', 'document'] as $kind) {
                $package = $executor->package($kind);

                if (($package['version'] ?? null) === null) {
                    return "the {$runtime} {$kind} writer did not report a version.";
                }
            }
        } catch (Throwable $e) {
            return mb_substr($e->getMessage(), 0, 300);
        }

        return null;
    }
}
