<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_font_objects', function (Blueprint $table): void {
            $table->string('sha256', 64);
            $table->string('kind', 16);
            $table->unsignedInteger('bytes');
            $table->timestamp('created_at');
            $table->primary(['sha256', 'kind']);
        });
        Schema::create('site_font_catalogues', function (Blueprint $table): void {
            $table->string('sha256', 64)->primary();
            $table->string('revision', 40);
            $table->longText('manifest_json');
            $table->timestamp('created_at');
        });
        Schema::create('site_font_state', function (Blueprint $table): void {
            $table->string('name', 40)->primary();
            $table->string('sha256', 64);
            $table->timestamp('updated_at');
        });
        Schema::create('site_font_manifests', function (Blueprint $table): void {
            $table->string('sha256', 64)->primary();
            $table->string('family', 100);
            $table->string('source', 10);
            $table->longText('manifest_json');
            $table->timestamp('verified_at')->nullable();
            $table->longText('verification_json')->nullable();
            $table->timestamp('created_at');
        });
        Schema::create('site_font_families', function (Blueprint $table): void {
            $table->string('source', 10);
            $table->string('family', 100);
            $table->string('manifest_sha256', 64);
            $table->timestamp('updated_at');
            $table->primary(['source', 'family']);
        });
        Schema::create('site_font_manifest_objects', function (Blueprint $table): void {
            $table->string('manifest_sha256', 64);
            $table->string('object_sha256', 64);
            $table->string('kind', 16);
            $table->primary(['manifest_sha256', 'object_sha256', 'kind']);
            $table->index(['object_sha256', 'kind']);
        });
        Schema::create('site_font_bindings', function (Blueprint $table): void {
            $table->unsignedBigInteger('lane_id');
            $table->string('revision', 33);
            $table->string('sha256', 64);
            $table->text('bindings_json');
            $table->timestamp('created_at');
            $table->primary(['lane_id', 'revision']);
        });
    }

    public function down(): void
    {
        foreach (['site_font_bindings', 'site_font_manifest_objects', 'site_font_families', 'site_font_manifests', 'site_font_state', 'site_font_catalogues', 'site_font_objects'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
