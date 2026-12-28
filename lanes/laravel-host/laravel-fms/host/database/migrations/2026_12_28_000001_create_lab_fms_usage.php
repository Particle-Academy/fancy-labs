<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_fms_usage', static function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->primary();
            $table->unsignedInteger('used')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_fms_usage');
    }
};
