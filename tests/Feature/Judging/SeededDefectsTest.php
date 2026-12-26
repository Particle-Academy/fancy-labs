<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Judging\Calibration\DefectLibrary;
use App\Lab\Judging\Calibration\DefectSites;
use App\Lab\Judging\Gates\GateEvaluator;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use FancyCms\Document\PageDoc;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\JudgingFixtures;
use Tests\TestCase;

final class SeededDefectsTest extends TestCase
{
    use RefreshDatabase;

    private const BRIEFS = ['saas-landing-kit-v1', 'bakery-local-kit-v1', 'law-firm-kit-v1'];

    public function test_every_defect_names_exactly_one_target_and_every_unsupported_one_says_why(): void
    {
        foreach (DefectLibrary::DEFECTS as $id => $d) {
            $this->assertCount(2, $d['target'], $id);
            $this->assertContains($d['target'][0], ['gate', 'criterion'], $id);
        }
        $targets = array_map(static fn ($d) => $d['target'][1], DefectLibrary::DEFECTS);
        // Several defects may share a target (C6 has three content defects since
        // 2026-11-12), but each still names exactly ONE, so a detection names its instrument.
        $this->assertGreaterThanOrEqual(3, count(array_keys($targets, 'C6')));
        foreach (DefectLibrary::UNSUPPORTED as $target => $why) {
            $this->assertNotContains($target, $targets);
            $this->assertNotSame('', $why);
        }
    }

    public function test_each_defect_applies_to_the_first_corpus_briefs_keeps_every_fact_and_stays_a_valid_document(): void
    {
        foreach (self::BRIEFS as $slug) {
            $brief = KitBriefs::find($slug);
            $reference = KitReferenceSites::site($brief);
            foreach (DefectLibrary::DEFECTS as $id => $d) {
                foreach ($d['severities'] as $severity) {
                    ['site' => $site, 'change' => $change] = DefectLibrary::apply($id, $severity, $reference, $brief);
                    $this->assertNotEmpty($change['edits'], "{$slug} {$id} {$severity}");
                    $this->assertNotSame(DefectSites::digest($reference), DefectSites::digest($site), "{$slug} {$id} changed nothing");
                    foreach ([...array_column($site['pages'], 'doc'), $site['header'], $site['footer']] as $doc) {
                        PageDoc::assert($doc, KitReferenceSites::nodeTypes());
                    }
                    // Facts survive every defect: a quality defect must not also fail C1's executable items.
                    foreach (KitBriefs::acceptance($brief) as $a) {
                        if ($a['type'] !== 'fact') {
                            continue;
                        }
                        $page = array_values(array_filter($site['pages'], static fn ($p) => $p['route'] === $a['page']))[0] ?? null;
                        $this->assertNotNull($page, "{$slug} {$id}: page {$a['page']} lost");
                        $text = KitReferenceSites::text($page['doc'])."\n".KitReferenceSites::text($site['header'])."\n".KitReferenceSites::text($site['footer']);
                        $this->assertStringContainsString($a['text'], $text, "{$slug} {$id} {$severity} removed a fact");
                    }
                }
            }
        }
    }

    public function test_the_new_c6_content_defects_change_the_words_and_nothing_about_presentation(): void
    {
        $brief = KitBriefs::find('saas-landing-kit-v1');
        $reference = KitReferenceSites::site($brief);
        foreach (['generic-copy', 'voice-shift'] as $defect) {
            foreach (['mild', 'severe'] as $severity) {
                ['site' => $site, 'change' => $change] = DefectLibrary::apply($defect, $severity, $reference, $brief);
                foreach ($change['edits'] as $e) {
                    $this->assertSame('content', $e['field'], "{$defect} {$severity} only rewrites copy");
                }
                $this->assertSame($severity === 'mild' ? 1 : min(3, count($change['edits'])), count($change['edits']));
                $styles = static fn (array $s) => array_map(static fn ($p) => array_map(static fn ($n) => $n['style'], $p['doc']['nodes']), $s['pages']);
                $this->assertSame($styles($reference), $styles($site), 'no style changed');
            }
        }
    }

    public function test_the_kit_exclusivity_defect_trips_g12_and_no_other_gate(): void
    {
        $brief = KitBriefs::find('saas-landing-kit-v1');
        $reference = KitReferenceSites::site($brief);
        $measures = JudgingFixtures::measures();
        $measures['site']['sitemap']['paths'] = array_column($reference['pages'], 'route');
        $evaluate = static fn (array $site) => array_column(GateEvaluator::evaluate(JudgingFixtures::collection(), JudgingFixtures::inspection(), $measures,
            $site, ['/', '/pricing'], KitReferenceSites::nodeTypes()), 'status', 'id');
        $this->assertSame('pass', $evaluate($reference)['G12'], 'the clean reference passes');
        $defective = $evaluate(DefectLibrary::apply('hand-rolled-button', 'severe', $reference, $brief)['site']);
        $this->assertSame('fail', $defective['G12']);
        unset($defective['G12']);
        $this->assertSame(array_fill_keys(array_keys($defective), 'pass'), $defective);
    }

    public function test_a_defect_site_is_audited_made_once_and_append_only(): void
    {
        $sites = new DefectSites;
        $a = $sites->create('saas-landing-kit-v1', 'lorem-ipsum', 'mild', 'calibration-agent', 'C6 sensitivity corpus');
        $b = $sites->create('saas-landing-kit-v1', 'lorem-ipsum', 'mild', 'someone-else', 'again');
        $this->assertSame($a['id'], $b['id']);
        $this->assertSame('calibration-agent', $b['created_by']);
        $this->assertSame(['criterion', 'C6'], [$a['target_kind'], $a['target_id']]);
        $this->assertSame(DefectSites::digest(KitReferenceSites::site(KitBriefs::find('saas-landing-kit-v1'))), $a['reference_digest']);
        $this->assertStringContainsString('Lorem ipsum', json_encode($a['site']));
        $this->assertIsObject($a['site']['forms']);

        $this->expectException(QueryException::class);
        DB::table('judging_defect_sites')->where('id', $a['id'])->update(['reason' => 'edited']);
    }
}
