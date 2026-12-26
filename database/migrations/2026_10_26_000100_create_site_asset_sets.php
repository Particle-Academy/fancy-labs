<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_asset_sets', function (Blueprint $table): void {
            $table->string('sha256', 64)->primary();
            // A changed set requires a changed approved brief, never replacement.
            $table->string('brief_digest', 64)->unique();
            $table->longText('manifest_json');
            $table->timestamp('created_at');
        });
        Schema::table('site_pages', function (Blueprint $table): void {
            // Null pins an empty set, including pages predating this migration.
            $table->string('asset_set_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_pages', fn (Blueprint $table) => $table->dropColumn('asset_set_sha256'));
        Schema::dropIfExists('site_asset_sets');
    }
};
