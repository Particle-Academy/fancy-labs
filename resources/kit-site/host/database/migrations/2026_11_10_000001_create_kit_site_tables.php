<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// What a kit site run leaves behind for its checks to count: form submissions
// and analytics beacons. One database per run, copied from the golden template.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submissions', function (Blueprint $table): void {
            $table->id();
            $table->string('form');
            $table->text('payload');
            $table->timestamp('created_at');
        });

        Schema::create('beacons', function (Blueprint $table): void {
            $table->id();
            $table->string('route');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('beacons');
        Schema::dropIfExists('submissions');
    }
};
