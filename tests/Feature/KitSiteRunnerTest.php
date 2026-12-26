<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\KitSite\KitSiteHost;
use App\Lab\KitSite\KitSiteRunner;
use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * Phase 1 runs the zero-paid reference lane ONLY. A model lane, or a reference
 * lane that would call the model reviewer, is refused before the host is even
 * prepared: nothing is built, served or billed.
 */
final class KitSiteRunnerTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_model_lane_is_refused_before_anything_is_built(): void
    {
        // LabRuns already refuses a model lane under `checks`; this is the
        // runner's own guard, for a model lane queued under the default policy.
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');

        $report = (new KitSiteRunner($this->hostThatMustNotBuild()))->run($laneId, $test);

        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid reference lane', $report->structural->reasoning);
        $this->assertFalse($report->isClean());
    }

    public function test_a_reference_lane_under_the_model_review_policy_is_refused(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => 'kit-v1'], 'model');

        $report = (new KitSiteRunner($this->hostThatMustNotBuild()))->run($laneId, $test);

        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
    }

    public function test_the_report_never_claims_a_semantic_verdict_for_a_reference(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');

        $summary = (new KitSiteRunner($this->hostThatMustNotBuild()))->run($laneId, $test)->toArray();

        $this->assertSame('kit-site', $summary['kind']);
        $this->assertSame('unknown', $summary['semantic']['outcome']);
        $this->assertSame(64, strlen($summary['acceptance_digest']));
    }

    /** @return array{0:int, 1:LabTest} */
    private function lane(array $config, string $policy): array
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('saas-landing-kit-v1');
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
