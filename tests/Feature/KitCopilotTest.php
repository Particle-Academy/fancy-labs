<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\Benchmarks;
use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\CopilotBriefs;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitCopilotRunner;
use App\Lab\KitSite\KitReferenceSites;
use App\Lab\KitSite\KitSiteHost;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * `human-plus-copilot` (.ai/plans/lab-full-kit-site-benchmark.md, section 6),
 * first slice: an MCP client drives a kit site's surfaces through
 * agent-integrations bridges, over the package's own relay, in a real browser.
 *
 * Zero paid: the client is the lab's scripted client, not a model. Coverage is
 * derived from what the run loaded, never declared.
 */
final class KitCopilotTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_copilot_brief_drives_a_kit_reference_site_page_that_exists(): void
    {
        $this->assertNotSame([], CopilotBriefs::all());

        foreach (CopilotBriefs::all() as $b) {
            $this->assertMatchesRegularExpression('/^copilot-[a-z0-9-]+-v1$/', $b['slug']);
            $site = KitReferenceSites::site(KitBriefs::find($b['site']));
            $this->assertContains($b['page'], array_column($site['pages'], 'route'), "{$b['slug']}: its page is in the site");
            $this->assertSame([], array_diff($b['bridges'], CopilotBriefs::BRIDGES), "{$b['slug']}: only bridges the host mounts");
            $this->assertNotSame([], $b['steps']);
        }
    }

    public function test_every_step_is_a_call_or_a_human_action_with_something_checked(): void
    {
        foreach (CopilotBriefs::all() as $b) {
            foreach ($b['steps'] as $i => $step) {
                $this->assertSame([], CopilotBriefs::stepErrors($step), "{$b['slug']} step {$i}");
            }
        }

        $this->assertNotSame([], CopilotBriefs::stepErrors(['call' => 'reaction_read']), 'a call that checks nothing is refused');
        $this->assertNotSame([], CopilotBriefs::stepErrors(['call' => 'reaction_read', 'human' => [['click' => 'x']], 'result' => []]), 'a step is one or the other');
        $this->assertNotSame([], CopilotBriefs::stepErrors(['call' => 'reaction_read', 'activity' => 'yes']), 'activity is null or a target');
    }

    public function test_the_content_reaction_brief_reads_toggles_and_sets_and_checks_the_page_and_activity(): void
    {
        $b = CopilotBriefs::find('copilot-content-reaction-v1');
        $calls = array_values(array_filter(array_column($b['steps'], 'call')));

        foreach (['tools/list', 'reaction_list', 'reaction_read', 'reaction_toggle', 'reaction_set'] as $tool) {
            $this->assertContains($tool, $calls);
        }

        $writes = array_filter($b['steps'], static fn (array $s): bool => in_array($s['call'] ?? null, ['reaction_toggle', 'reaction_set'], true) && ($s['ok'] ?? true));
        foreach ($writes as $step) {
            $this->assertArrayHasKey('dom', $step, 'every write the agent makes is checked on the rendered page');
            $this->assertArrayHasKey('activity', $step, 'and says whether AgentActivity must fire');
        }
        $this->assertNotEmpty(array_filter($b['steps'], static fn (array $s): bool => isset($s['human'])), 'the human acts too, and the agent sees it');
        $this->assertNotEmpty(array_filter($b['steps'], static fn (array $s): bool => ($s['ok'] ?? true) === false && array_key_exists('activity', $s) && $s['activity'] === null), 'a refused write fires no activity');
    }

    public function test_each_copilot_brief_is_an_approved_test_with_only_the_zero_paid_copilot_lane(): void
    {
        foreach (CopilotBriefs::all() as $b) {
            $test = (new LabTests)->findBySlug($b['slug']);

            $this->assertNotNull($test, $b['slug']);
            $this->assertSame([TestSpec::LAB_SITES, 'copilot', 'approved'], [$test['lab'], $test['kind'], $test['status']]);
            $lanes = (new TestLanes)->forTest($test['id']);
            $this->assertCount(1, $lanes);
            $this->assertSame(['php', 'reference', null, 'copilot-v1'], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        }
    }

    public function test_the_copilot_benchmark_bundles_the_copilot_briefs_and_declares_nothing(): void
    {
        $benchmark = (new Benchmarks)->find('human-plus-copilot');
        $this->assertNotNull($benchmark);

        $slugs = array_map(static fn (int $id): string => (string) (new LabTests)->find($id)['slug'], $benchmark['tests']);
        sort($slugs);
        $expected = array_column(CopilotBriefs::all(), 'slug');
        sort($expected);

        $this->assertSame($expected, $slugs);
        $this->assertSame([], $benchmark['packages'], 'coverage is derived from what the run loaded');
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_is_built(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new KitCopilotRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);

        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => 'copilot-v1'], 'model');
        $report = (new KitCopilotRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('kit-copilot', $report->toArray()['kind']);
    }

    public function test_a_copilot_lane_is_not_credited_with_the_prism_browser_sidecar(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'kit-copilot']);

        $this->assertNotContains('prism-browser', array_column($used, 'repo'), 'it drives its own browser');
    }

    /** @return array{0:int, 1:LabTest} */
    private function lane(array $config, string $policy): array
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('copilot-content-reaction-v1');
        $run = (new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function hostThatMustNotBuild(): KitSiteHost
    {
        return new class extends KitSiteHost
        {
            public function ensure(?callable $say = null, bool $refresh = false): array
            {
                throw new RuntimeException('The host must not be prepared for a refused lane.');
            }
        };
    }
}
