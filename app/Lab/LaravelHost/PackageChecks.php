<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

/**
 * Judges one `laravel-host` capture (LaravelHostRunner::capture) for one
 * package. Runners capture and checks judge, so a fixture can be re-judged
 * without a host. Each implementation lists its steps in STEPS, in the order
 * the brief names them.
 */
interface PackageChecks
{
    /** @return list<string> */
    public static function steps(): array;

    /**
     * @param  array<string,mixed>  $run
     * @return array{steps: list<array<string,mixed>>, failures: list<array{check:string, step:?int, detail:string, unknown:bool}>}
     */
    public static function evaluate(array $run): array;

    /** The one-line pass verdict: what passing every step means for this package. */
    public static function passSummary(): string;
}
