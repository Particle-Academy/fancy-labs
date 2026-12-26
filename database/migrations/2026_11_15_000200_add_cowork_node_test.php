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
| 2026-11-15: cowork-node-v1, the Node leg of the `cowork` benchmark
| (fancy-cowork-js as the server), as a NEW test beside cowork-laravel-v2, never
| a change to it.
|
| Through LabTests (draft, request), the lab's audited path. Approval is
| REQUESTED and NOT given: approving a test is a person's decision, so it waits at
| awaiting_approval on every database, the live lab's and a fresh one. The lane runtime is `php`, the
| lab's side, as passkeys-node-v1's is: the backend under test is the brief's `node`. Its author
| is `cowork-node-lane`, not `builtin`: a builtin is seeded approved, and this is
| not. Adds rows only, no table. Idempotent: a slug that exists is skipped.
*/
return new class extends Migration
{
    private const SLUG = 'cowork-node-v1';

    public const AUTHOR = 'cowork-node-lane';

    public function up(): void
    {
        if (DB::table('lab_tests')->where('slug', self::SLUG)->exists()) {
            return;
        }
        $b = CoworkBriefs::find(self::SLUG);

        $tests = new LabTests;
        $draft = $tests->draft(new TestSpec(
            lab: TestSpec::LAB_SITES,
            title: $b['title'],
            brief: $b['brief'],
            structural: $b['structural'],
            semantic: $b['semantic'],
            kind: 'cowork',
        ), self::AUTHOR);

        DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
        (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => CoworkRunner::REFERENCE]]);
        $tests->requestApproval($draft['id']);
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->where('slug', self::SLUG)->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
