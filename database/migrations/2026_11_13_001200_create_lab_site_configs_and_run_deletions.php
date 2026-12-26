<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Two owner requirements (2026-11-13).
|
| lab_site_configs: the site a sites-lab lane left behind, as fancy-cms
| configuration -- every page document, the shared regions, and the asset and
| font pins it needs to render -- keyed to its run and lane, so /sites/saved can
| render it as a visitor sees it. One row per lane. `state` says whether it is
| the FINISHED page (what the reviewer judged) or the last DRAFT of a build that
| never finished. Written by App\Lab\Sites\SiteConfigs.
|
| lab_run_deletions: one audit line per deleted run (App\Lab\Lanes\RunDeletion),
| via the CLI or the run room. The run's rows are gone; this says who removed
| what, when, and what it had cost.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_site_configs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('run_id')->index();
            $table->foreignId('lane_id')->unique();
            $table->unsignedBigInteger('test_id')->index();
            $table->string('builder', 32);
            $table->string('model', 96)->nullable();
            // finished | draft
            $table->string('state', 16);
            $table->string('revision', 64)->nullable();
            $table->longText('config_json');
            $table->string('config_sha256', 64);
            $table->unsignedSmallInteger('page_count');
            // Set when the row was recovered from stored data after the fact.
            $table->timestamp('backfilled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('lab_run_deletions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('run_id')->index();
            $table->unsignedBigInteger('test_id')->nullable();
            $table->string('lab', 32);
            // cli | ui
            $table->string('via', 8);
            $table->string('actor', 191)->nullable();
            $table->json('summary');
            $table->timestamp('deleted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_run_deletions');
        Schema::dropIfExists('lab_site_configs');
    }
};
