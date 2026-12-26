<?php

use Illuminate\Database\Migrations\Migration;

// Preserve the deployed migration identity. The retired voting surface no
// longer seeds consumers; existing ledger rows remain untouched in both directions.
return new class extends Migration
{
    public function up(): void {}

    public function down(): void {}
};
