<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commission_ledger', function (Blueprint $table): void {
            $table->id();
            $table->string('origin_member_id');
            $table->string('recipient_member_id');
            $table->unsignedInteger('level');
            $table->string('tier');
            $table->bigInteger('amount_cents');
            $table->string('metric');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_ledger');
    }
};
