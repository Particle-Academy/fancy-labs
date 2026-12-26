<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Named bundles of lab tests, certified as a whole.
 *
 * Membership follows a test through its revisions (LabTests::revise carries it),
 * because a revision is the same test with new words, and a benchmark that
 * silently lost a member on every revision would shrink without anyone deciding.
 */
final class Benchmarks
{
    /** @return list<array{id:int, slug:string, title:string, description:?string, packages:list<string>, tests:list<int>}> */
    public function all(): array
    {
        return DB::table('lab_benchmarks')->orderBy('slug')->get()->map(fn (object $b): array => $this->shape($b))->all();
    }

    /** @return array{id:int, slug:string, title:string, description:?string, packages:list<string>, tests:list<int>}|null */
    public function find(string $slug): ?array
    {
        $row = DB::table('lab_benchmarks')->where('slug', $slug)->first();

        return $row === null ? null : $this->shape($row);
    }

    /**
     * Create or replace a benchmark.
     *
     * @param  list<int>  $testIds
     * @param  list<string>  $packages  repo names it declares
     */
    public function save(string $slug, string $title, array $testIds, array $packages = [], ?string $description = null): array
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) !== 1) {
            throw new RuntimeException('A benchmark slug is lowercase letters, digits and dashes.');
        }

        foreach ($packages as $package) {
            if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $package) !== 1) {
                throw new RuntimeException("'{$package}' is not a repo name.");
            }
        }

        $missing = array_diff($testIds, DB::table('lab_tests')->whereIn('id', $testIds)->pluck('id')->map(fn ($id): int => (int) $id)->all());
        if ($missing !== []) {
            throw new RuntimeException('No such test: '.implode(', ', $missing));
        }

        if ($testIds === []) {
            throw new RuntimeException('A benchmark needs at least one test.');
        }

        DB::transaction(function () use ($slug, $title, $testIds, $packages, $description): void {
            $existing = DB::table('lab_benchmarks')->where('slug', $slug)->value('id');
            $values = ['title' => $title, 'description' => $description, 'packages' => json_encode(array_values(array_unique($packages))), 'updated_at' => now()];

            $id = $existing === null
                ? DB::table('lab_benchmarks')->insertGetId(['slug' => $slug, 'created_at' => now()] + $values)
                : (int) $existing;

            if ($existing !== null) {
                DB::table('lab_benchmarks')->where('id', $id)->update($values);
                DB::table('lab_benchmark_tests')->where('benchmark_id', $id)->delete();
            }

            foreach (array_unique($testIds) as $testId) {
                DB::table('lab_benchmark_tests')->insert(['benchmark_id' => $id, 'test_id' => $testId, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        return (array) $this->find($slug);
    }

    /** A revision inherits its predecessor's memberships. */
    public static function carryTo(int $fromTestId, int $toTestId): void
    {
        DB::table('lab_benchmark_tests')->where('test_id', $fromTestId)->update(['test_id' => $toTestId, 'updated_at' => now()]);
    }

    public static function forgetTest(int $testId): void
    {
        DB::table('lab_benchmark_tests')->where('test_id', $testId)->delete();
    }

    private function shape(object $b): array
    {
        return [
            'id' => (int) $b->id,
            'slug' => (string) $b->slug,
            'title' => (string) $b->title,
            'description' => $b->description,
            'packages' => array_values(array_map('strval', json_decode((string) $b->packages, true) ?: [])),
            'tests' => DB::table('lab_benchmark_tests')->where('benchmark_id', $b->id)->orderBy('test_id')->pluck('test_id')->map(fn ($id): int => (int) $id)->all(),
        ];
    }
}
