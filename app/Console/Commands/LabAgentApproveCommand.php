<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Tests\LabTests;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * An AGENT approves a ZERO-PAID test (LabTests::approveAsAgent), under the owner's
 * ruling of 2026-11-15 (ForceTheQuestion q_0c6611d8: "agents may approve zero-paid
 * tests"). The owner-authorized advisor brief has its own narrowly scoped
 * exception; its paid execution still needs a separate owner run approval.
 * Other paid tests stay person-only. The approval records the agent and the
 * ruling on the test and in lab_test_approvals; the test page shows it.
 *
 *   php artisan lab:agent-approve test-88 --agent="claude cowork" --note="releases fancy-cowork-js 0.3.0"
 */
final class LabAgentApproveCommand extends Command
{
    protected $signature = 'lab:agent-approve
        {id : The test, as 88 or test-88}
        {--agent= : Which agent approves; recorded in the audit}
        {--note= : Why; recorded in the audit}';

    protected $description = 'Approve zero-paid tests or the specifically owner-authorized advisor brief as an agent. Paid run authorization remains separate. Audited.';

    public function handle(LabTests $tests): int
    {
        $id = preg_match('/^(?:test-)?([1-9][0-9]*)$/', trim((string) $this->argument('id')), $m) === 1 ? (int) $m[1] : null;
        if ($id === null) {
            $this->error('Name the test by id, as 88 or test-88.');

            return self::FAILURE;
        }

        try {
            $test = $tests->approveAsAgent($id, (string) $this->option('agent'), (string) $this->option('note'));
        } catch (RuntimeException $e) {
            $this->error("Test {$id} was not approved; nothing changed: ".$e->getMessage());

            return self::FAILURE;
        }

        $ruling = $test['approval_ruling'];
        $reply = isset($ruling['answer']) ? "answer {$ruling['answer']}: " : '';
        $this->info("Test {$id} ({$test['title']}) is approved by agent {$test['approved_by_agent']} under owner ruling {$ruling['question']} ({$reply}\"{$ruling['text']}\").");

        return self::SUCCESS;
    }
}
