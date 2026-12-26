<?php

declare(strict_types=1);

namespace Tests\Unit\Judging;

use App\Lab\Judging\Gates\GateEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\JudgingFixtures as F;

/**
 * The twelve gates (research 7.2) are code, never a model. Each case breaks ONE
 * thing in a clean fixture and asserts that exactly its gate fails: a gate that
 * also trips on someone else's defect would make the seeded-defect calibration
 * unable to say which instrument caught what.
 */
final class GateEvaluatorTest extends TestCase
{
    private static function evaluate(?callable $mutate = null): array
    {
        $in = ['collection' => F::collection(), 'inspection' => F::inspection(), 'measures' => F::measures(), 'site' => F::site(), 'briefed' => F::routes()];
        if ($mutate !== null) {
            $mutate($in);
        }

        return GateEvaluator::evaluate($in['collection'], $in['inspection'], $in['measures'], $in['site'], $in['briefed'], F::nodeTypes());
    }

    private static function statuses(array $gates): array
    {
        return array_column($gates, 'status', 'id');
    }

    public function test_a_clean_site_passes_all_twelve_gates(): void
    {
        $gates = self::evaluate();
        $this->assertSame(['G1', 'G2', 'G3', 'G4', 'G5', 'G6', 'G7', 'G8', 'G9', 'G10', 'G11', 'G12'], array_column($gates, 'id'));
        $this->assertSame(array_fill_keys(array_column($gates, 'id'), 'pass'), self::statuses($gates));
        $this->assertTrue(GateEvaluator::allPass($gates));
    }

    public static function defects(): array
    {
        return [
            'G1 not served' => ['G1', function (array &$in): void {
                $in['collection'] = ['served' => false, 'error' => 'host build failed'];
            }],
            // A wholly client-rendered route fails G2 AND G10 (no h1 on the first
            // byte); the single-gate defect is a first byte without the nav.
            'G2 nav only after hydration' => ['G2', function (array &$in): void {
                $in['measures']['routes'][1]['ssr']['seo']['hasNav'] = false;
            }],
            // A briefed page the site never built (and so never links to).
            'G3 a briefed route missing' => ['G3', function (array &$in): void {
                $in['briefed'][] = '/signup';
            }],
            'G4 footer differs on one page' => ['G4', function (array &$in): void {
                $in['measures']['routes'][1]['landmarks']['footer'] = '<footer></footer>';
            }],
            'G5 broken nav href' => ['G5', function (array &$in): void {
                $in['measures']['routes'][0]['links'][] = ['href' => '/pricng', 'inNav' => false, 'path' => '/pricng'];
                $in['measures']['site']['links'][] = ['path' => '/pricng', 'status' => 404];
            }],
            'G6 console error' => ['G6', function (array &$in): void {
                $in['inspection']['pages'][0]['checks']['console']['errors'][] = 'Uncaught TypeError: x is undefined';
            }],
            'G7 low contrast' => ['G7', function (array &$in): void {
                $in['inspection']['pages'][2]['checks']['contrast']['violations'][] = ['id' => 'color-contrast', 'impact' => 'serious', 'count' => 1, 'nodes' => [['target' => 'p']]];
            }],
            'G8 a 400px element' => ['G8', function (array &$in): void {
                $in['measures']['routes'][0]['reflow'][320] = ['scrollWidth' => 400, 'clientWidth' => 320];
            }],
            'G9 invalid html' => ['G9', function (array &$in): void {
                $in['measures']['routes'][0]['validity'] = ['errors' => [['rule' => 'close-order', 'message' => "Stray end tag '</p>'"]], 'warnings' => 0, 'errorCount' => 1];
            }],
            'G10 duplicate titles' => ['G10', function (array &$in): void {
                $in['measures']['routes'][1]['ssr']['seo']['title'] = 'Title home';
            }],
            'G11 layout shift' => ['G11', function (array &$in): void {
                $in['measures']['routes'][0]['vitals']['cls'] = 0.24;
            }],
            'G12 hand-rolled button' => ['G12', function (array &$in): void {
                $in['site']['pages'][0]['doc']['nodes']['n3'] = ['id' => 'n3', 'type' => 'html', 'parent' => 'n1', 'order' => 'a1', 'props' => ['html' => '<button class="btn">Buy</button>'], 'style' => []];
            }],
        ];
    }

    #[DataProvider('defects')]
    public function test_each_seeded_defect_fails_exactly_its_own_gate(string $gate, callable $mutate): void
    {
        $statuses = self::statuses(self::evaluate($mutate));
        $this->assertSame('fail', $statuses[$gate], "{$gate} must catch its defect");
        unset($statuses[$gate]);
        $this->assertSame(array_fill_keys(array_keys($statuses), 'pass'), $statuses, "only {$gate} may fail");
    }

    public function test_a_missing_validator_is_not_measured_never_a_pass(): void
    {
        $gates = self::statuses(self::evaluate(function (array &$in): void {
            $in['measures']['validator'] = ['name' => 'html-validate', 'version' => null, 'error' => 'not installed'];
            foreach ($in['measures']['routes'] as &$r) {
                unset($r['validity']);
            }
        }));
        $this->assertSame('not_measured', $gates['G9']);
        $this->assertFalse(GateEvaluator::allPass(self::evaluate(function (array &$in): void {
            $in['measures']['validator']['version'] = null;
        })));
    }

    /**
     * Found on the first real run (2026-11-12): the sidecar crashed, measured no
     * route, and G5 and G8 still read "pass" -- zero links all resolve, zero
     * widths all fit. An empty measurement must never pass a gate.
     */
    public function test_when_the_sidecar_measured_nothing_no_route_gate_passes(): void
    {
        $gates = self::statuses(self::evaluate(function (array &$in): void {
            $in['measures'] = ['errors' => ['gates wrote no result']];
        }));
        foreach (['G2', 'G3', 'G4', 'G5', 'G8', 'G9', 'G10', 'G11'] as $id) {
            $this->assertSame('not_measured', $gates[$id], $id);
        }
        $this->assertFalse(GateEvaluator::allPass(self::evaluate(function (array &$in): void {
            $in['measures'] = ['errors' => ['gates wrote no result']];
        })));
    }

    public function test_cls_with_no_measurement_is_not_measured(): void
    {
        $gates = self::statuses(self::evaluate(function (array &$in): void {
            $in['measures']['routes'][0]['vitals']['cls'] = null;
        }));
        $this->assertSame('not_measured', $gates['G11']);
    }

    public function test_two_first_byte_titles_fail_seo_basics_and_name_the_one_a_reader_sees(): void
    {
        $gates = self::evaluate(function (array &$in): void {
            $in['measures']['routes'][1]['ssr']['seo']['titles'] = ['Fancy', 'Title pricing'];
        });
        $g10 = array_values(array_filter($gates, static fn ($g) => $g['id'] === 'G10'))[0];
        $this->assertSame('fail', $g10['status']);
        $this->assertStringContainsString('2 <title> elements', $g10['detail']);
        $this->assertStringContainsString('"Fancy"', $g10['detail']);
    }

    public function test_a_missing_sitemap_fails_seo_basics(): void
    {
        $gates = self::statuses(self::evaluate(function (array &$in): void {
            $in['measures']['site']['sitemap'] = ['status' => 404, 'paths' => []];
        }));
        $this->assertSame('fail', $gates['G10']);
    }
}
