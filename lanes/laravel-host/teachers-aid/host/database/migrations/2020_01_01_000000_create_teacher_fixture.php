<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_teacher_courses', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->boolean('is_published')->default(false);
        });
        Schema::create('lab_teacher_replies', function (Blueprint $table): void {
            $table->id();
            $table->string('scenario');
            $table->string('state');
            $table->text('payload');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_teacher_replies');
        Schema::dropIfExists('lab_teacher_courses');
    }
};
