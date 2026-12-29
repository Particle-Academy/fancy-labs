<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\Preservation\TableComparison;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TableComparisonTest extends TestCase
{
    public function test_volatile_rows_are_compared_only_while_the_application_is_down(): void
    {
        foreach (['cache', 'sessions'] as $table) {
            $this->assertTrue(TableComparison::shouldCompare($table, true));
            $this->assertFalse(TableComparison::shouldCompare($table, false));
        }
        foreach (['lab_tests', 'lab_runs', 'migrations'] as $table) {
            $this->assertTrue(TableComparison::shouldCompare($table, true));
            $this->assertTrue(TableComparison::shouldCompare($table, false));
        }
    }

    public function test_every_row_mismatch_names_the_affected_table_without_row_values(): void
    {
        foreach ([[1, 0, 0], [0, 2, 1]] as [$missing, $extra, $allowed]) {
            try {
                TableComparison::assertRows('lab_tests', $missing, $extra, $allowed);
                $this->fail('A row mismatch was accepted.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('lab_tests', $error->getMessage());
            }
        }
    }

    public function test_exact_rows_and_authorized_additions_pass(): void
    {
        TableComparison::assertRows('lab_tests', 0, 1, 1);
        TableComparison::assertRows('lab_lane_activities', 0, 4, null);
        $this->addToAssertionCount(2);
    }
}
