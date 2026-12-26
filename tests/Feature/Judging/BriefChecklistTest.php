<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Judging\Checklist\BriefChecklist;
use App\Lab\Judging\Checklist\ChecklistStore;
use App\Lab\KitSite\KitBriefs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

final class BriefChecklistTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_acceptance_item_becomes_an_executable_item_and_each_semantic_sentence_a_judged_one(): void
    {
        $brief = KitBriefs::find('saas-landing-kit-v1');
        $items = BriefChecklist::derive($brief);
        $ids = array_column($items, 'id');

        foreach (KitBriefs::acceptance($brief) as $a) {
            $this->assertContains($a['id'], $ids);
        }
        $executable = array_values(array_filter($items, static fn ($i) => $i['kind'] === 'executable'));
        $judged = array_values(array_filter($items, static fn ($i) => $i['kind'] === 'judged'));
        $this->assertCount(count(KitBriefs::acceptance($brief)), $executable);
        $this->assertNotEmpty($judged);
        $this->assertStringContainsString('No invented plans', implode(' ', array_column($judged, 'text')));

        // Interactions count toward functional flows (C2) as well as coverage.
        $form = $items[array_search('form:/signup:signup', $ids, true)];
        $this->assertSame(['C1', 'C2'], $form['criteria']);
        $fact = $items[array_search('fact:/:1', $ids, true)];
        $this->assertSame(['C1'], $fact['criteria']);
    }

    public function test_the_checklist_is_derived_once_and_frozen(): void
    {
        $store = new ChecklistStore;
        $first = $store->freeze('saas-landing-kit-v1');
        $again = $store->freeze('saas-landing-kit-v1');
        $this->assertSame($first['digest'], $again['digest']);
        $this->assertDatabaseCount('judging_checklists', 1);
        $this->assertNull($first['reviewed_by'], 'derived by code, not yet reviewed by a person');

        $store->markReviewed('saas-landing-kit-v1', 1, 'owner@example.test');
        $this->assertSame('owner@example.test', $store->current('saas-landing-kit-v1')['reviewed_by']);
    }

    public function test_a_brief_that_changed_after_freezing_keeps_its_frozen_checklist_until_a_new_version_is_asked_for(): void
    {
        $store = new ChecklistStore;
        $store->freeze('saas-landing-kit-v1');

        $changed = KitBriefs::find('saas-landing-kit-v1');
        $changed['acceptance']['facts']['/'][] = 'A fact added later';
        $this->assertSame(1, $store->freeze('saas-landing-kit-v1', $changed)['version']);

        $v2 = $store->freeze('saas-landing-kit-v1', $changed, newVersion: true);
        $this->assertSame(2, $v2['version']);
        $this->assertContains('Page / states: A fact added later', array_column($v2['items'], 'text'));
    }

    public function test_an_unknown_brief_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        (new ChecklistStore)->freeze('no-such-brief');
    }
}
