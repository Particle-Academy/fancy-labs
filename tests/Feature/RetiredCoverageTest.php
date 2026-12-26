<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\LabCertification;
use App\Lab\Certify\RetiredCoverage;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** An owner-retired requirement ends only for the exact definitions named, and only while its replacement is required. */
final class RetiredCoverageTest extends TestCase
{
    use RefreshDatabase;

    private string $commit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->commit = str_repeat('a', 40);
        foreach (['lab_lane_activities', 'lab_lanes', 'lab_runs', 'lab_test_lanes', 'lab_benchmark_tests', 'lab_benchmarks', 'lab_test_amendments', 'lab_tests'] as $table) {
            DB::table($table)->delete();
        }
    }

    public function test_without_an_entry_the_successor_still_inherits(): void
    {
        [, $new] = $this->replaced();
        $this->mapTest(run: true);

        $this->assertContains($new['id'], $this->required('fancy-map', []));
    }

    public function test_an_entry_ends_the_inheritance_and_keeps_the_replacement_and_its_rulings(): void
    {
        [$old, $new] = $this->replaced();
        $map = $this->mapTest(run: true);
        $this->entry($old['digest']);

        $plan = (new LabCertification)->plan('fancy-map');
        $this->assertSame([$map['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertSame([['test' => $new['key'], 'from' => $old['key'], 'replacement' => 'map-consumer-v1', 'rulings' => ['r1']]], $plan['retired']);
        $this->assertSame($plan['retired'], (new LabCertification)->evaluate('fancy-map', '1.0.0', $this->commit)['certificate']['retired_coverage'] ?? null);
    }

    public function test_other_packages_of_the_same_test_are_untouched(): void
    {
        [$old, $new] = $this->replaced();
        $this->mapTest(run: true);
        $this->entry($old['digest']);

        $plan = (new LabCertification)->plan('react-fancy');
        $this->assertContains($new['id'], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertSame([], $plan['retired']);
    }

    public function test_another_definition_is_not_covered_by_the_entry(): void
    {
        [, $new] = $this->replaced();
        $this->mapTest(run: true);

        $this->assertContains($new['id'], $this->required('fancy-map', [str_repeat('0', 64)]));
    }

    public function test_the_old_requirement_stands_while_the_replacement_does_not_cover_the_package(): void
    {
        [$old, $new] = $this->replaced();
        $this->assertContains($new['id'], $this->required('fancy-map', [$old['digest']]), 'No replacement test at all.');

        $map = $this->mapTest(run: true);
        DB::table('lab_tests')->where('id', $map['id'])->update(['status' => 'awaiting_approval']);
        $this->assertContains($new['id'], $this->required('fancy-map', [$old['digest']]), 'The replacement is not approved.');
    }

    public function test_what_the_current_revision_itself_used_is_still_required(): void
    {
        [$old, $new] = $this->replaced();
        $this->mapTest(run: true);
        $this->ran($new, ['fancy-map']);

        $this->assertContains($new['id'], $this->required('fancy-map', [$old['digest']]));
    }

    /** @return array{0:array<string,mixed>, 1:array<string,mixed>} */
    private function replaced(): array
    {
        $old = $this->approved('Site with a map', 'site', 'kit-v1');
        $new = $this->approved('Site without a map', 'site', 'kit-v1');
        $this->ran($old, ['fancy-map', 'react-fancy']);
        (new LabTests)->supersedeBy($old['id'], $new['id'], 'Map removed', 'test');

        return [$old, $new];
    }

    private function mapTest(bool $run): array
    {
        $map = $this->approved('Map', 'map', 'map-v1');
        DB::table('lab_tests')->where('id', $map['id'])->update(['slug' => 'map-consumer-v1']);
        if ($run) {
            $this->ran($map, ['fancy-map']);
        }

        return $map;
    }

    /** @param list<string> $digests */
    private function required(string $package, array $digests): array
    {
        $this->entry(...$digests);

        return array_column(array_column((new LabCertification)->plan($package)['tests'], 'test'), 'id');
    }

    private function entry(string ...$digests): void
    {
        $this->app->instance(RetiredCoverage::class, new RetiredCoverage([
            ['package' => 'fancy-map', 'replacement' => 'map-consumer-v1', 'rulings' => ['r1'], 'digests' => array_values($digests)],
        ]));
    }

    /** @param list<string> $repos */
    private function ran(array $test, array $repos): void
    {
        $run = DB::table('lab_runs')->insertGetId([
            'test_id' => $test['id'], 'lab' => 'sites', 'digest' => $test['digest'], 'mode' => 'queue', 'lane_order' => '[]',
            'state' => 'done', 'review_policy' => 'checks', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $lane = DB::table('lab_test_lanes')->where('test_id', $test['id'])->first();
        DB::table('lab_lanes')->insert([
            'run_id' => $run, 'test_lane_id' => $lane->id, 'position' => 1, 'builder' => 'reference', 'runtime' => 'php', 'reference' => $lane->reference,
            'status' => 'clean', 'structural_outcome' => 'pass', 'semantic_outcome' => 'unknown',
            'used' => json_encode(array_map(fn (string $repo): array => ['repo' => $repo, 'ecosystem' => 'npm', 'name' => '@particle-academy/'.$repo, 'reference' => $this->commit], $repos)),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function approved(string $title, string $kind, string $reference): array
    {
        $tests = new LabTests;
        $test = $tests->draft(new TestSpec(lab: 'sites', title: $title, brief: $title, structural: 's', semantic: 'm', kind: $kind), 'test');
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => $reference]]);
        $tests->requestApproval($test['id']);

        return $tests->approve($test['id']);
    }
}
