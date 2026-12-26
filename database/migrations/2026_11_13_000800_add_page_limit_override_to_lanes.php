<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| A per-lane override of the per-page build limit (owner, 2026-11-13,
| q_6497d32b). On the test lane it is the configured default for that lane;
| on the run lane it is what the lane actually ran under, recorded when the
| run is created so a later edit never rewrites history. Null = the config
| default (`lab.budget.sites.per_page_usd`, $1 on Sonnet).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_test_lanes', function (Blueprint $table): void {
            $table->decimal('page_limit_usd', 12, 6)->nullable()->after('reference');
        });
        Schema::table('lab_lanes', function (Blueprint $table): void {
            $table->decimal('page_limit_usd', 12, 6)->nullable()->after('reference');
        });
    }

    public function down(): void
    {
        Schema::table('lab_lanes', function (Blueprint $table): void {
            $table->dropColumn('page_limit_usd');
        });
        Schema::table('lab_test_lanes', function (Blueprint $table): void {
            $table->dropColumn('page_limit_usd');
        });
    }
};
