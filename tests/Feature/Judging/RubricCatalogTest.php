<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Judging\Rubrics\RubricCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

final class RubricCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_there_are_at_least_two_variants_phrasing_every_judged_criterion_differently(): void
    {
        $catalog = new RubricCatalog;
        $variants = $catalog->variants('site-quality');
        $this->assertGreaterThanOrEqual(2, count($variants));

        $a = $catalog->get('site-quality', 'anchored');
        $b = $catalog->get('site-quality', 'deduction');
        foreach ($a->judgedCriteria() as $id) {
            $this->assertNotSame($a->prompt($id), $b->prompt($id), "{$id} must be phrased independently in each variant");
            $this->assertNotSame('', trim($a->prompt($id)));
        }
        $this->assertNotSame($a->digest, $b->digest);
    }

    public function test_every_criterion_has_a_source_and_the_default_weights_sum_to_one(): void
    {
        $rubric = (new RubricCatalog)->get('site-quality', 'anchored');
        $this->assertSame(['C1', 'C2', 'C3', 'C4', 'C5', 'C6', 'C7', 'C8', 'C9', 'C10', 'C11'], array_keys($rubric->criteria));
        foreach ($rubric->criteria as $id => $c) {
            $this->assertNotSame('', $c['source'], $id);
        }
        $this->assertEqualsWithDelta(1.0, array_sum(array_column($rubric->criteria, 'weight')), 1e-9);
        $this->assertSame(['C1', 'C3', 'C4', 'C5', 'C6', 'C7', 'C8', 'C9', 'C11'], $rubric->judgedCriteria());
    }

    public function test_a_version_is_frozen_the_first_time_it_is_seen(): void
    {
        $catalog = new RubricCatalog;
        $first = $catalog->freeze('site-quality', 'anchored');
        $this->assertDatabaseHas('judging_rubric_versions', ['rubric_id' => 'site-quality', 'version' => 1, 'variant' => 'anchored', 'digest' => $first->digest]);

        // Seen again unchanged: fine, and still one row.
        $catalog->freeze('site-quality', 'anchored');
        $this->assertDatabaseCount('judging_rubric_versions', 1);
    }

    public function test_editing_a_frozen_version_without_bumping_it_is_refused(): void
    {
        $data = require database_path('data/judging_rubrics.php');
        (new RubricCatalog($data))->freeze('site-quality', 'anchored');

        $data['site-quality']['versions'][1]['variants']['anchored']['C3']['question'] = 'A quietly reworded question.';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('bump its version');
        (new RubricCatalog($data))->freeze('site-quality', 'anchored');
    }

    public function test_a_judged_criterion_missing_from_a_variant_is_refused(): void
    {
        $data = require database_path('data/judging_rubrics.php');
        unset($data['site-quality']['versions'][1]['variants']['deduction']['C7']);
        $this->expectException(RuntimeException::class);
        (new RubricCatalog($data))->get('site-quality', 'deduction');
    }
}
