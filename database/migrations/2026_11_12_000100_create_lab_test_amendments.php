<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The audit of every change to an APPROVED test's words (LabTests::amend):
| which revision superseded which, the slug, both digests, who, and why.
| An approved test is otherwise frozen.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_test_amendments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('from_test_id')->index();
            $table->foreignId('to_test_id')->index();
            $table->string('slug')->nullable();
            $table->string('from_digest', 64);
            $table->string('to_digest', 64);
            $table->string('actor');
            $table->text('reason');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_test_amendments');
    }
};
