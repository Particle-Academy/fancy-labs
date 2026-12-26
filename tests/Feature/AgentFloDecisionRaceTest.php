<?php

declare(strict_types=1);

namespace Tests\Feature;

use LabAgentFlo\DecisionRace;
use Tests\TestCase;

final class AgentFloDecisionRaceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $file = base_path('lanes/agent-flo/host/DecisionRace.php');
        if (is_file($file)) {
            require_once $file;
        }
    }

    public function test_one_approved_winner_requires_exactly_one_write_and_a_named_loser(): void
    {
        $this->assertTrue(class_exists(DecisionRace::class), 'The two-connection decision control is missing.');
        $rows = [['outcome' => 'decided', 'status' => 'approved'], ['outcome' => 'refused', 'reason' => 'not_open']];
        $this->assertTrue(DecisionRace::valid($rows, 1));
        $this->assertFalse(DecisionRace::valid($rows, 0));
        $this->assertFalse(DecisionRace::valid($rows, 2));
    }

    public function test_rejection_writes_nothing_and_two_winners_or_database_errors_fail(): void
    {
        $this->assertTrue(class_exists(DecisionRace::class), 'The two-connection decision control is missing.');
        $winner = ['outcome' => 'decided', 'status' => 'rejected'];
        $loser = ['outcome' => 'refused', 'reason' => 'not_open'];
        $this->assertTrue(DecisionRace::valid([$winner, $loser], 0));
        $this->assertFalse(DecisionRace::valid([$winner, $loser], 1));
        $this->assertFalse(DecisionRace::valid([$winner, $winner], 0));
        $this->assertFalse(DecisionRace::valid([$winner, ['outcome' => 'error', 'reason' => 'database locked']], 0));
        $this->assertFalse(DecisionRace::valid([$loser, $loser], 0));
        $this->assertFalse(DecisionRace::valid([], 0));
    }
}
