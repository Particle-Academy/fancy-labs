<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Judging\Panel\JudgeCall;
use App\Lab\Judging\Panel\JudgePrompt;
use App\Lab\Judging\Panel\JudgeSpec;
use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\Judging\Rounds\ChangeRequests;
use App\Lab\Judging\Rubrics\RubricCatalog;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use App\Lab\Sites\SiteStructuredSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeSiteCollector;
use Tests\TestCase;
use UnexpectedValueException;

/**
 * Prompt template site-judge/v2 (Prism's advice, 2026-11-12): short artifact
 * ids with no slashes, each text artifact wrapped in <artifact id="...">, the
 * valid ids listed, evidence as an ENUM of exactly those ids, and no internal
 * gate ids anywhere. C6 v2 sees text only and must quote before it scores.
 */
final class JudgePromptV2Test extends TestCase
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

    private function judgeCall(string $criterion, string $unit, int $version)
    {
        $points = new ScoringPoints(new FakeSiteCollector);
        $point = $points->create('saas-landing-kit-v1', KitReferenceSites::site(KitBriefs::find('saas-landing-kit-v1')), ['kind' => 'reference']);
        $rubric = (new RubricCatalog)->get('site-quality', 'anchored', $version);

        return JudgePrompt::render(JudgeSpec::find('haiku-5-5'), $rubric, $criterion, $unit, (new ChangeRequests)->target('saas-landing-kit-v1', null, 0),
            $points->pack($points->get($point['id'])), $points->inspection($points->get($point['id'])), 0);
    }

    public function test_artifact_ids_are_short_slash_free_and_listed_and_text_artifacts_are_wrapped(): void
    {
        $call = $this->judgeCall('C3', '/pricing', 1);
        $this->assertSame('site-judge/v2', $call->templateId);
        foreach (array_keys($call->idMap) as $id) {
            $this->assertMatchesRegularExpression('/\A[a-z0-9-]+\z/', $id);
        }
        $this->assertSame(['capture-pricing-375', 'capture-pricing-768', 'capture-pricing-1280'], array_map(fn ($n) => array_search($n, $call->idMap, true), $call->images));
        $this->assertStringContainsString('VALID ARTIFACT IDS: capture-pricing-375, capture-pricing-768, capture-pricing-1280, html-pricing, gates', $call->prompt);
        $this->assertStringContainsString('<artifact id="html-pricing">', $call->prompt);
        $this->assertStringContainsString('</artifact>', $call->prompt);
        $this->assertStringNotContainsString('capture//pricing', $call->prompt);
    }

    public function test_no_internal_gate_id_reaches_any_judge_prompt(): void
    {
        foreach ([['C3', '/'], ['C4', 'site'], ['C6', '/pricing'], ['C1', 'site']] as [$c, $u]) {
            foreach ([1, 2] as $v) {
                $this->assertDoesNotMatchRegularExpression('/\bG(1[0-2]|[1-9])\b/', $this->judgeCall($c, $u, $v)->prompt, "{$c} v{$v}");
            }
        }
    }

    public function test_evidence_is_an_enum_of_exactly_the_valid_ids_inside_the_site_schema_subset(): void
    {
        $call = $this->judgeCall('C5', '/', 1);
        $schema = $call->schema->toArray();
        $this->assertSame([], SiteStructuredSchema::violations($schema));
        $this->assertSame(array_keys($call->idMap), $schema['properties']['evidence']['items']['enum']);
        // Evidence and reasoning come before the score.
        $this->assertSame(['evidence', 'reason', 'score'], array_keys($schema['properties']));
    }

    public function test_c6_v2_sees_text_only_and_must_quote_what_the_page_says_before_scoring(): void
    {
        $call = $this->judgeCall('C6', '/pricing', 2);
        $this->assertSame([], $call->images, 'no screenshots for copy');
        $this->assertSame(['text-pricing', 'html-pricing', 'gates'], array_keys($call->idMap));
        $this->assertStringContainsString('<artifact id="text-pricing">', $call->prompt);
        $schema = $call->schema->toArray();
        $this->assertSame(['evidence', 'quotes', 'reason', 'score'], array_keys($schema['properties']));
        $this->assertSame(['text-pricing', 'html-pricing'], $schema['properties']['quotes']['items']['properties']['artifact']['enum']);

        $parsed = JudgePrompt::parse($call, ['evidence' => ['text-pricing'], 'quotes' => [['artifact' => 'text-pricing', 'quote' => 'Both plans have a 30-day free trial']],
            'reason' => 'Specific prices.', 'score' => '0.75']);
        $this->assertSame(0.75, $parsed['score']);
        $this->assertSame(['text//pricing'], $parsed['evidence'], 'stored under the internal artifact name (type/route, as html//pricing)');
        $this->assertSame('Both plans have a 30-day free trial', $parsed['quotes'][0]['quote']);
    }

    public function test_a_quote_the_page_does_not_contain_is_refused(): void
    {
        $call = $this->judgeCall('C6', '/pricing', 2);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('does not contain');
        JudgePrompt::parse($call, ['evidence' => ['text-pricing'], 'quotes' => [['artifact' => 'text-pricing', 'quote' => 'Enterprise plan at $499 a month']],
            'reason' => 'r', 'score' => '1']);
    }

    /**
     * Found in A/B arm v2 (2026-11-12): judges quoted text from the Inertia page
     * data inside the HTML, where JSON escapes "/" as "\/". "$90/year" was in the
     * artifact as "$90\/year", and a correct quote was refused.
     */
    public function test_a_quote_of_json_escaped_page_data_is_found(): void
    {
        $call = $this->judgeCall('C6', '/pricing', 2);
        $texts = $call->quoteTexts;
        // Only in the escaped page data, nowhere in the page's own text.
        $this->assertStringNotContainsString('$777/decade', $texts['html-pricing']);
        $texts['html-pricing'] .= ' <div data-page="{&quot;tab&quot;:&quot;Agency: $777\/decade, 9 seats&quot;}"></div>';
        $call = new JudgeCall($call->judge, $call->criterion, $call->unit, $call->variant, $call->repeat, $call->templateId, $call->system,
            $call->prompt, $call->images, $call->imagePaths, $call->schema, $call->artifactHashes, $call->promptHash, $call->itemized, $call->idMap, true, $texts);
        $parsed = JudgePrompt::parse($call, ['evidence' => ['html-pricing'], 'quotes' => [['artifact' => 'html-pricing', 'quote' => 'Agency: $777/decade, 9 seats']],
            'reason' => 'r', 'score' => '0.75']);
        $this->assertSame('Agency: $777/decade, 9 seats', $parsed['quotes'][0]['quote']);
    }

    public function test_quotes_are_required_for_c6_v2(): void
    {
        $call = $this->judgeCall('C6', '/pricing', 2);
        $this->expectException(UnexpectedValueException::class);
        JudgePrompt::parse($call, ['evidence' => ['text-pricing'], 'quotes' => [], 'reason' => 'r', 'score' => '1']);
    }

    public function test_an_invented_id_is_refused(): void
    {
        $call = $this->judgeCall('C3', '/pricing', 1);
        $this->expectException(UnexpectedValueException::class);
        JudgePrompt::parse($call, ['evidence' => ['capture-pricing-9999'], 'reason' => 'r', 'score' => '0.5']);
    }

    public function test_c6_v1_under_the_v2_template_still_sees_its_screenshots(): void
    {
        $call = $this->judgeCall('C6', '/pricing', 1);
        $this->assertCount(3, $call->images);
        $this->assertArrayNotHasKey('quotes', $call->schema->toArray()['properties']);
    }
}
