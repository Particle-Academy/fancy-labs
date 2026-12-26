<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_budget_sessions', function (Blueprint $table): void {
            $table->string('session', 64)->primary();
            $table->timestamp('created_at');
        });
        Schema::create('site_budget_calls', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('session', 64)->index();
            $table->foreign('session')->references('session')->on('site_budget_sessions');
            $table->string('subject', 191);
            $table->string('model', 96);
            $table->string('purpose', 32);
            $table->unsignedBigInteger('reserved_micros');
            $table->unsignedBigInteger('actual_micros')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('settled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_budget_calls');
        Schema::dropIfExists('site_budget_sessions');
    }
};
