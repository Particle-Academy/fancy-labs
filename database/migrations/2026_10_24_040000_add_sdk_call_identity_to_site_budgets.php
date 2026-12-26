<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_budget_calls', function (Blueprint $table): void {
            $table->string('call_key', 191)->nullable();
            $table->unique(['session', 'call_key']);
        });
    }

    public function down(): void
    {
        Schema::table('site_budget_calls', function (Blueprint $table): void {
            $table->dropUnique(['session', 'call_key']);
            $table->dropColumn('call_key');
        });
    }
};
