<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The wider document briefs are approved, runnable built-ins.
 *
 * A brief is resolved by slug (and run from the lab like any test), and a lane run
 * needs a lane: a brief that lands as a draft, without a slug or without a
 * lane is one nobody can run, and it would read as missing coverage only to
 * someone who went looking.
 */
final class WiderDocumentBriefsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_wider_brief_is_an_approved_runnable_built_in(): void
    {
        $briefs = require database_path('data/doc_briefs.php');
        $this->assertCount(9, $briefs);

        foreach ($briefs as $b) {
            $test = (new LabTests)->findBySlug($b['slug']);

            $this->assertNotNull($test, $b['slug']);
            $this->assertSame('documents', $test['lab']);
            $this->assertSame($b['kind'], $test['kind']);
            $this->assertSame('approved', $test['status']);
            $this->assertSame($b['brief'], $test['brief']);
            $this->assertNotSame([], (new TestLanes)->forTest($test['id']), "{$b['slug']} has no lane");
        }
    }

    public function test_three_briefs_per_kind(): void
    {
        $briefs = require database_path('data/doc_briefs.php');
        $counts = array_count_values(array_column($briefs, 'kind'));
        ksort($counts);

        $this->assertSame(['deck' => 3, 'document' => 3, 'workbook' => 3], $counts);
    }
}
