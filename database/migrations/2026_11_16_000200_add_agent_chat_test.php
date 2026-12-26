<?php

declare(strict_types=1);

use App\Lab\AgentChat\AgentChatBriefs;
use App\Lab\AgentChat\AgentChatRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| 2026-11-15, for the agent chat framework (CC-fancy-0042): fancy-chat-php,
| fancy-chat-prism-php, fancy-chat-ui and fancy-chat-js. Each brief in
| database/data/agent_chat_briefs.php as an `agent-chat` site test with the one
| zero-paid lane, agent-chat-v1.
|
| Through LabTests (draft, request), the lab's audited path. Approval is
| REQUESTED and not given here: approving is a decision, taken afterwards with
| `php artisan lab:agent-approve` under the owner's ruling for zero-paid tests
| (q_0c6611d8), so the audit names who approved it and why. Its author is
| `agent-chat-lane`, not `builtin`: a builtin is seeded approved. Adds rows only.
| Idempotent: a slug that exists is skipped.
*/
return new class extends Migration
{
    public const AUTHOR = 'agent-chat-lane';

    public function up(): void
    {
        $tests = new LabTests;
        foreach (AgentChatBriefs::all() as $b) {
            if (DB::table('lab_tests')->where('slug', $b['slug'])->exists()) {
                continue;
            }
            $draft = $tests->draft(new TestSpec(
                lab: TestSpec::LAB_SITES,
                title: $b['title'],
                brief: $b['brief'],
                structural: $b['structural'],
                semantic: $b['semantic'],
                kind: 'agent-chat',
            ), self::AUTHOR);

            DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => $b['slug']]);
            (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => AgentChatRunner::REFERENCE]]);
            $tests->requestApproval($draft['id']);
        }
    }

    public function down(): void
    {
        foreach (DB::table('lab_tests')->whereIn('slug', array_column(AgentChatBriefs::all(), 'slug'))->pluck('id') as $id) {
            (new LabTests)->delete((int) $id);
        }
    }
};
