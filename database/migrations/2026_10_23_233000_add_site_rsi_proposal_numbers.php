<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_rsi_passes', function (Blueprint $table): void {
            $table->unsignedInteger('proposal_number')->default(0);
            $table->unsignedInteger('source_proposal_number')->nullable();
            $table->string('failure_code', 96)->nullable();
            $table->unique(['baseline_pass_id', 'source_proposal_number'], 'site_rsi_trial_proposal_unique');
        });
    }

    public function down(): void
    {
        Schema::table('site_rsi_passes', function (Blueprint $table): void {
            $table->dropUnique('site_rsi_trial_proposal_unique');
            $table->dropColumn(['proposal_number', 'source_proposal_number', 'failure_code']);
        });
    }
};
