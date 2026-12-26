<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Certify\Benchmarks;
use App\Lab\Tests\LabTests;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Define a benchmark: a named bundle of tests certified as a whole.
 *
 *   php artisan lab:benchmark                                 # list
 *   php artisan lab:benchmark kit-site --title="..." --test=27 --test=intake-triage
 *   php artisan lab:benchmark kit-site ... --package=fancy-inertia
 *
 * `--package` DECLARES coverage. Most coverage needs no declaration: it is
 * derived from what the benchmark's runs used. A declaration widens what must
 * pass, and is satisfied only by runs that recorded the package at the commit.
 */
final class LabBenchmarkCommand extends Command
{
    protected $signature = 'lab:benchmark
        {slug? : The benchmark to create or replace; omit to list}
        {--title= : What it benchmarks}
        {--description= : Longer description}
        {--test=* : Test ids, keys (test-12) or slugs}
        {--package=* : Repo names it declares it covers}';

    protected $description = 'Create, replace or list lab benchmarks (named bundles of tests certified as a whole).';

    public function handle(): int
    {
        $benchmarks = new Benchmarks;
        $slug = $this->argument('slug');

        if ($slug === null) {
            $this->table(['benchmark', 'title', 'tests', 'declares'], array_map(static fn (array $b): array => [
                $b['slug'], $b['title'], implode(', ', array_map(LabTests::key(...), $b['tests'])), implode(', ', $b['packages']) ?: '(derived only)',
            ], $benchmarks->all()));

            return self::SUCCESS;
        }

        $store = new LabTests;
        $ids = [];
        foreach ((array) $this->option('test') as $handle) {
            $test = $store->resolve((string) $handle);
            if ($test === null) {
                $this->error("No such test: {$handle}");

                return self::FAILURE;
            }
            $ids[] = (int) $test['id'];
        }

        try {
            $saved = $benchmarks->save((string) $slug, (string) ($this->option('title') ?: $slug), $ids,
                array_values((array) $this->option('package')), $this->option('description') ?: null);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Saved benchmark {$saved['slug']}: ".count($saved['tests']).' test(s).');

        return self::SUCCESS;
    }
}
