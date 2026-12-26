<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\Heuristics\CollectorChecks;
use App\Lab\Heuristics\CollectorConformance;
use ParticleAcademy\Conformance\Conformance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\CollectorEvidence;

final class CollectorConformanceTest extends TestCase
{
    public function test_missing_shared_browser_rows_cannot_pass_the_legacy_consumer_checks(): void
    {
        [$result, $fixture] = CollectorEvidence::control();
        unset($result['conformance']);

        $this->assertSame(['conformance.inventory'], array_column(CollectorChecks::evaluate($result, $fixture)['failures'], 'check'));
    }

    public function test_the_pinned_loader_supplies_all_five_rows_but_sends_no_expected_answers_to_the_browser(): void
    {
        $job = CollectorConformance::job();
        $this->assertSame('0.71.0', Conformance::version());
        $this->assertSame(CollectorConformance::IDS, $job['row_ids']);
        $this->assertSame(5, $job['row_count']);
        $this->assertCount(5, $job['cases']);
        foreach ($job['cases'] as $row) {
            $this->assertSame(['id', 'input'], array_keys($row));
            $this->assertSame('browser', $row['input']['operation']);
        }
    }

    public static function rows(): array
    {
        $cases = [];
        foreach (['npm', 'script'] as $variant) {
            foreach (range(0, 4) as $index) {
                $cases[$variant.' row '.($index + 13)] = [$variant, $index];
            }
        }

        return $cases;
    }

    #[DataProvider('rows')]
    public function test_each_negative_control_fails_only_its_own_shared_row(string $variant, int $index): void
    {
        [$result, $fixture] = CollectorEvidence::control();
        $this->assertSame([], CollectorChecks::evaluate($result, $fixture)['failures']);
        $observed = &$result['conformance']['variants'][$variant][$index];
        if ($index === 0 || $index === 2) {
            $observed['requests'] = $result['conformance']['variants'][$variant][1]['requests'];
        } elseif ($index === 1) {
            $observed['requests'] = [];
        } else {
            $batch = json_decode($observed['requests'][0]['body'], true, flags: JSON_THROW_ON_ERROR);
            if ($index === 3) {
                $batch['events'][0]['title'] .= 'T';
            } else {
                $batch['events'][1]['target']['name'] = 'input-sentinel';
            }
            $observed['requests'][0]['body'] = json_encode($batch, JSON_THROW_ON_ERROR);
        }
        // A browser's self-reported answer cannot conceal a wrong raw body.
        $observed['events'] = CollectorConformance::rows()[$index]['expected']['events'];
        $this->assertSame([$variant.'.'.CollectorConformance::IDS[$index]], array_column(CollectorChecks::evaluate($result, $fixture)['failures'], 'check'));
    }

    #[DataProvider('rows')]
    public function test_missing_and_repeated_rows_fail_the_inventory(string $variant, int $index): void
    {
        [$result, $fixture] = CollectorEvidence::control();
        unset($result['conformance']['variants'][$variant][$index]);
        $this->assertSame(['conformance.inventory'], array_column(CollectorChecks::evaluate($result, $fixture)['failures'], 'check'));
        [$result, $fixture] = CollectorEvidence::control();
        $result['conformance']['variants'][$variant][$index] = $result['conformance']['variants'][$variant][($index + 1) % 5];
        $this->assertSame(['conformance.inventory'], array_column(CollectorChecks::evaluate($result, $fixture)['failures'], 'check'));
    }

    public function test_a_denied_row_still_needs_its_own_measured_browser_execution(): void
    {
        [$result, $fixture] = CollectorEvidence::control();
        unset($result['conformance']['variants']['npm'][0]['measurement']);
        $this->assertSame(['npm.'.CollectorConformance::IDS[0]], array_column(CollectorChecks::evaluate($result, $fixture)['failures'], 'check'));
    }

    public function test_raw_fields_outside_the_projection_cannot_carry_form_values(): void
    {
        [$result, $fixture] = CollectorEvidence::control();
        $request = &$result['conformance']['variants']['npm'][4]['requests'][0];
        $batch = json_decode($request['body'], true, flags: JSON_THROW_ON_ERROR);
        $batch['unprojected'] = 'container-sentinel';
        $request['body'] = json_encode($batch, JSON_THROW_ON_ERROR);
        $this->assertSame(['npm.'.CollectorConformance::IDS[4]], array_column(CollectorChecks::evaluate($result, $fixture)['failures'], 'check'));
        $request['body'] = str_replace('container-sentinel', 'container\\u002dsentinel', $request['body']);
        $this->assertSame(['npm.'.CollectorConformance::IDS[4]], array_column(CollectorChecks::evaluate($result, $fixture)['failures'], 'check'));
    }

    public function test_the_declared_count_and_published_version_are_required(): void
    {
        foreach (['row_count' => 4, 'version' => 'other', 'row_ids' => []] as $field => $wrong) {
            [$result, $fixture] = CollectorEvidence::control();
            $result['conformance'][$field] = $wrong;
            $this->assertSame(['conformance.inventory'], array_column(CollectorChecks::evaluate($result, $fixture)['failures'], 'check'));
        }
    }
}
