<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_page_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lane_id')->constrained('lab_lanes')->cascadeOnDelete();
            $table->string('revision', 64);
            $table->string('kind', 16);
            $table->string('actor', 16);
            $table->unsignedSmallInteger('op_count');
            $table->string('delivery', 16);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('failure_code', 64)->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamps();
            $table->index(['lane_id', 'id']);
            $table->index(['delivery', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_page_events');
    }
};
