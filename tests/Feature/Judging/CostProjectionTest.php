<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Judging\Calibration\CalibrationRunner;
use App\Lab\Judging\Calibration\DefectSites;
use App\Lab\Judging\Panel\CostEstimate;
use App\Lab\Judging\Panel\CostProjection;
use App\Lab\Judging\Panel\JudgeCall;
use App\Lab\Judging\Panel\JudgeSpec;
use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeJudgeGateway;
use Tests\Support\FakeSiteCollector;
use Tests\TestCase;

/**
 * The projection beside the worst case: what a planned call is EXPECTED to cost,
 * learned from a calibration that ran. The worst case prices every image at
 * the model's bound (5,000 tokens) and every output token; a real C6 call used
 * about 6,400 to 8,700 input tokens in all.
 */
final class CostProjectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['judging.artifacts_root' => sys_get_temp_dir().'/flabs-judging-test-'.bin2hex(random_bytes(4))]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory((string) config('judging.artifacts_root'));
        parent::tearDown();
    }

    public function test_image_tokens_and_output_are_learned_from_a_finished_calibration_and_priced_per_planned_call(): void
    {
        $points = new ScoringPoints(new FakeSiteCollector);
        $clean = $points->create('saas-landing-kit-v1', KitReferenceSites::site(KitBriefs::find('saas-landing-kit-v1')), ['kind' => 'reference']);
        $site = (new DefectSites)->create('saas-landing-kit-v1', 'lorem-ipsum', 'mild', 't', 'r');
        $defect = $points->create('saas-landing-kit-v1', $site['site'], ['kind' => 'defect', 'defect_site_id' => $site['id']]);

        // Every recorded call "used" its text at 4 characters a token, the model's
        // tool overhead, and exactly 1,500 tokens per image.
        $overhead = (int) config('lab.prices.models.claude-haiku-5-5.tool_overhead_tokens');
        $tokens = fn (JudgeCall $c) => intdiv(mb_strlen($c->system) + mb_strlen($c->prompt), 4)
            + (int) config('lab.prices.models.'.$c->judge->model.'.tool_overhead_tokens') + 1500 * count($c->images);
        $cal = (new CalibrationRunner)->run([$clean['id'], $defect['id']], ['haiku-5-5'], ['sonnet-5-5', 'opus-5-5'], ['anchored'], 1,
            new FakeJudgeGateway(fn () => 0.75, [], $tokens), [], ['C6']);

        $p = CostProjection::fromCalibration($cal['id']);
        $this->assertEqualsWithDelta(1500, $p->imageTokens, 2);
        $this->assertSame(50.0, $p->outputTokens['claude-haiku-5-5']);
        $this->assertGreaterThan(0, $p->calls);

        // A planned text-only call is priced on its own text, without images.
        $judge = JudgeSpec::find('haiku-5-5');
        $price = config('lab.prices.models.claude-haiku-5-5');
        $usd = $p->usd($judge, 4000, 0);
        $expected = ((1000 + $overhead) * $price['input'] + 50 * $price['output']) / 1_000_000 * 1.1;
        $this->assertEqualsWithDelta($expected, $usd, 0.000001, 'rounded to the micro-dollar, as the ledger stores');
        $this->assertLessThan(CostEstimate::of($judge, 4000, 0)['usd'], $usd, 'a projection is below the worst case');
    }
}
