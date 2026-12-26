<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\SiteReview;
use App\Lab\Sites\SiteReviewEvidence;
use App\Lab\Sites\SiteVerdict;
use InvalidArgumentException;
use Prism\Browser\Capture\CapturedPage;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;
use UnexpectedValueException;

final class SiteReviewEvidenceTest extends TestCase
{
    public function test_review_has_all_three_images_measured_facts_and_computed_page_checks(): void
    {
        $evidence = new SiteReviewEvidence(ReferencePages::premium(), SiteCaptureFixtures::pages(true));
        $this->assertCount(3, $evidence->images());
        $this->assertSame(600, $evidence->measured()[375]['scrollWidth']);
        $this->assertSame(375, $evidence->measured()[375]['viewportWidth']);
        $this->assertSame([], array_filter($evidence->checks, fn (array $check): bool => $check['severity'] === 'error'));
        $this->assertGreaterThan(1, $evidence->documentFacts['node_types']['heading']);
        $this->assertArrayNotHasKey('doc', $evidence->documentFacts);
        $review = SiteReview::parse($this->answer(), []);
        $this->assertTrue($review->professional());
        $this->assertSame(['mobile_overflow'], $review->withMeasured($evidence->measured())->gatesHit);
    }

    public function test_no_review_evidence_can_exist_without_three_complete_measured_captures(): void
    {
        foreach ([[], array_slice(SiteCaptureFixtures::pages(), 0, 2)] as $pages) {
            try {
                new SiteReviewEvidence(ReferencePages::premium(), $pages);
                $this->fail('Incomplete captures were accepted.');
            } catch (InvalidArgumentException $error) {
                $this->assertSame('Three complete measured site captures are required.', $error->getMessage());
            }
        }
    }

    public function test_clipped_or_unmeasured_images_cannot_be_graded_as_complete_pages(): void
    {
        foreach ([true, false] as $clipped) {
            $pages = SiteCaptureFixtures::pages();
            $p = $pages[0];
            $pages[0] = new CapturedPage($p->width, $p->capturedWidth, $p->viewportHeight,
                $p->pageHeight, $p->capturedHeight, $clipped, $p->image, $p->bytes, $clipped ? $p->facts : null);
            try {
                new SiteReviewEvidence(ReferencePages::premium(), $pages);
                $this->fail('A clipped or unmeasured image was accepted.');
            } catch (InvalidArgumentException $error) {
                $this->assertSame('Three complete measured site captures are required.', $error->getMessage());
            }
        }
    }

    private function answer(): array
    {
        return [
            'scores' => array_fill_keys(array_keys(SiteVerdict::WEIGHTS), 90),
            'gates' => array_fill_keys(SiteVerdict::GATES, false),
            'defects' => [], 'summary' => 'Clear hierarchy at all three widths.',
        ];
    }

    public function test_missing_dimensions_and_wrong_gate_types_cannot_be_silently_scored(): void
    {
        $missing = $this->answer();
        unset($missing['scores']['responsive']);
        $wrong = $this->answer();
        $wrong['gates']['mobile_overflow'] = 'false';
        $outOfRange = $this->answer();
        $outOfRange['scores']['visual_design'] = 900;
        foreach ([$missing, $wrong, $outOfRange] as $answer) {
            try {
                SiteReview::parse($answer, []);
                $this->fail('Malformed reviewer output was graded.');
            } catch (UnexpectedValueException $error) {
                $this->assertSame('The site reviewer answered outside its schema.', $error->getMessage());
            }
        }
    }

    public function test_host_refuses_invalid_scores_in_every_dimension_instead_of_clamping(): void
    {
        foreach (array_keys(SiteVerdict::WEIGHTS) as $dimension) {
            foreach ([-1, 101, 90.5, '90', NAN, INF] as $value) {
                $answer = $this->answer();
                $answer['scores'][$dimension] = $value;
                try {
                    SiteReview::parse($answer, []);
                    $this->fail('An invalid '.$dimension.' score was accepted or clamped.');
                } catch (UnexpectedValueException $error) {
                    $this->assertSame('The site reviewer answered outside its schema.', $error->getMessage());
                }
            }
        }
        foreach ([0, 100] as $boundary) {
            $answer = $this->answer();
            $answer['scores'] = array_fill_keys(array_keys(SiteVerdict::WEIGHTS), $boundary);
            $this->assertSame($answer['scores'], SiteReview::parse($answer, [])->dimensions);
        }
    }
}
