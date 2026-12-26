<?php

declare(strict_types=1);

use App\Lab\Cowork\CoworkBriefs;
use App\Lab\Cowork\CoworkRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-14: cowork-laravel-v2, the `cowork` benchmark over Genie's WebSockets
| service, after the owner refused laravel/reverb and pusher/pusher-php-server
| (q_63a8ab0c).
|
| A NEW test, not a revision: cowork-laravel-v1 is approved, so frozen, and its
| run 703 is the evidence for published certificates, which are kept. Through
| LabTests (draft, request, approve), the lab's audited path. Adds rows only, no
| table. Idempotent: a brief whose slug exists is skipped.
*/
return new class extends Migration
{
    private const SLUG = 'cowork-laravel-v2';

    public function up(): void
    {
        $b = CoworkBriefs::find(self::SLUG);
        if (DB::table('lab_tests')->where('slug', $b['slug'])->exists()) {
            return;
        }

        $tests = new LabTests;
        $draft = $tests->draft(new TestSpec(
            lab: TestSpec::LAB_SITES,
            title: $b['title'],
            brief: $b['brief'],
            structural: $b['structural'],
            semantic: $b['semantic'],
            kind: 'cowork',
        ), 'builtin');

        DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
        (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => CoworkRunner::REFERENCE]]);
        $tests->requestApproval($draft['id']);
        $tests->approve($draft['id']);
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->where('slug', self::SLUG)->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
