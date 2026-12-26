<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_pages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lane_id')->unique()->constrained('lab_lanes')->cascadeOnDelete();
            $table->longText('session_json');
            $table->longText('document_json');
            $table->string('finished_revision', 64)->nullable();
            $table->longText('finished_document_json')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_pages');
    }
};
