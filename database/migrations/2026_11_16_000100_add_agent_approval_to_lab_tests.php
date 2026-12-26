<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Agent approval of zero-paid tests (owner, 2026-11-15, ForceTheQuestion
 * q_0c6611d8: "agents may approve zero-paid tests"). The test row says which
 * agent approved it and under which ruling; lab_test_approvals is the audit
 * trail of every agent approval and of every return to a person when a lane
 * change made such a test paid. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_tests', function (Blueprint $table): void {
            $table->string('approved_by_agent')->nullable();
            $table->text('approval_ruling')->nullable();
        });

        Schema::create('lab_test_approvals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('test_id')->index();
            $table->string('actor');
            $table->string('action');
            $table->string('digest')->nullable();
            $table->text('ruling')->nullable();
            $table->text('lanes')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_test_approvals');
        Schema::table('lab_tests', function (Blueprint $table): void {
            $table->dropColumn(['approved_by_agent', 'approval_ruling']);
        });
    }
};
