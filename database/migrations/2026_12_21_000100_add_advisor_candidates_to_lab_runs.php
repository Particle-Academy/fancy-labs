<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_runs', static function (Blueprint $table): void {
            $table->json('advisor_candidates')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lab_runs', static function (Blueprint $table): void {
            $table->dropColumn('advisor_candidates');
        });
    }
};
