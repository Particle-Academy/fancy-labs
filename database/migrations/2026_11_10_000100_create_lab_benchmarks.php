<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Benchmarks: a named bundle of tests, certified as a whole (owner, 2026-11-10:
| "we don't need lab suites for each package, you can bundle them by feature or
| whole benchmarks that combine several packages").
|
| `packages` is what the benchmark DECLARES it covers, as repo names. Most
| coverage is not declared but derived from what each run used
| (App\Lab\Certify\UsedPackages); a declaration widens what must pass, and is
| still only satisfied by a run whose recorded `used` shows the package at the
| commit being certified.
|
| Seeded with `charlotte-website`: every approved site brief, the closest the
| lab has today to "charlotte builds a whole website".
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_benchmarks', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->unique();
            $table->string('title');
            $table->text('description')->nullable();
            $table->json('packages');
            $table->timestamps();
        });

        Schema::create('lab_benchmark_tests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('benchmark_id')->index();
            $table->foreignId('test_id')->index();
            $table->timestamps();
            $table->unique(['benchmark_id', 'test_id']);
        });

        $id = DB::table('lab_benchmarks')->insertGetId([
            'slug' => 'charlotte-website',
            'title' => 'Charlotte builds a website',
            'description' => 'Every approved site brief, built by charlotte on fancy-cms through the Prism stack, checked, captured and reviewed. Covers whatever those runs used.',
            'packages' => '[]',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (DB::table('lab_tests')->where('lab', 'sites')->where('status', 'approved')->orderBy('id')->pluck('id') as $testId) {
            DB::table('lab_benchmark_tests')->insert(['benchmark_id' => $id, 'test_id' => $testId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_benchmark_tests');
        Schema::dropIfExists('lab_benchmarks');
    }
};
