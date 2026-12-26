<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_rsi_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('proof_run_id')->nullable()->constrained('lab_runs')->nullOnDelete();
            $table->string('budget_session', 64)->unique();
            $table->string('build_model', 96);
            $table->string('review_model', 96);
            $table->longText('dataset_json');
            $table->unsignedBigInteger('accepted_pass_id')->nullable();
            $table->string('state', 32);
            $table->timestamps();
        });
        Schema::create('site_rsi_passes', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('session_id')->constrained('site_rsi_sessions')->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->string('kind', 16);
            $table->unsignedBigInteger('baseline_pass_id')->nullable();
            $table->string('state', 32);
            $table->longText('guide');
            $table->string('guide_hash', 64);
            $table->string('package_version', 96);
            $table->string('package_reference', 64);
            $table->longText('stack_json');
            $table->string('stack_hash', 64);
            $table->longText('proposal_json')->nullable();
            $table->longText('decision_json')->nullable();
            $table->timestamps();
            $table->unique(['session_id', 'number']);
        });
        Schema::create('site_rsi_runs', function (Blueprint $table): void {
            $table->foreignId('run_id')->primary()->constrained('lab_runs')->cascadeOnDelete();
            $table->foreignId('pass_id')->constrained('site_rsi_passes')->restrictOnDelete();
            $table->unsignedBigInteger('test_id');
            $table->string('split', 8);
            $table->unique(['pass_id', 'test_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_rsi_runs');
        Schema::dropIfExists('site_rsi_passes');
        Schema::dropIfExists('site_rsi_sessions');
    }
};
