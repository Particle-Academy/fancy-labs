<?php

use App\Lab\Cowork\NeutralCoworkBriefs;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        NeutralCoworkBriefs::revise();
    }

    public function down(): void
    {
        // Audited historical revisions and approvals are never removed on rollback.
    }
};
