<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| What a lane USED (App\Lab\Certify\UsedPackages): every first-party package it
| exercised, with the commit that was installed. Lab-run certificates are matched
| against it.
|
| Its own column, NOT a key in `stack`. A site lane's stack is an instrument
| identity: SiteRsi compares its sha256 to the guide snapshot's, so adding a key
| there made every proof read as stale (23 tests went red the moment it was
| tried). `used` is derived AFTER the run from what was installed; the stack is
| what the run was launched with. Two facts, two columns.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_lanes', function (Blueprint $table): void {
            $table->json('used')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lab_lanes', function (Blueprint $table): void {
            $table->dropColumn('used');
        });
    }
};
