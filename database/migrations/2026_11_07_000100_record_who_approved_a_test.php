<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Who approved a test. `approved_at` already existed; the approver did not, so
| an approval said when and never who.
|
| A user id, deliberately WITHOUT a foreign key: this is an audit record, and a
| cascade or a null-on-delete would erase who signed off the moment their
| account went. Every approval made before this column is null, and the test
| page says "not recorded" rather than guessing.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_tests', function (Blueprint $table): void {
            $table->unsignedBigInteger('approved_by')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('lab_tests', function (Blueprint $table): void {
            $table->dropIndex(['approved_by']);
            $table->dropColumn('approved_by');
        });
    }
};
