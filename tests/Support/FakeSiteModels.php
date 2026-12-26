<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\RunLog;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\SiteCallBudget;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SiteReviewEvidence;
use App\Lab\Sites\SiteSessions;
use App\Lab\Sites\SiteTools;
use App\Lab\Sites\SiteVerdict;
use App\Lab\Tests\LabTest;
use Closure;

/** Explicit fake provider; no fake score is browser/model proof. */
final class FakeSiteModels implements SiteModelGateway
{
    public int $buildCalls = 0;

    public int $reviewCalls = 0;

    public bool $finish = true;

    public ?SiteReviewEvidence $seen = null;

    public ?Closure $afterBuild = null;

    public ?Closure $reviewAnswer = null;

    public function build(int $laneId, LabTest $test, string $model, SiteCallBudget $budget, string $guidance = '', ?RunLog $log = null): array
    {
        $budget->admit(0.2);
        $this->buildCalls++;
        $tools = new SiteTools(new SiteSessions, $laneId);
        $read = json_decode($tools->call('cms_get'), true, flags: JSON_THROW_ON_ERROR);
        $doc = ReferencePages::premium();
        $ops = [['t' => 'set_meta', 'patch' => $doc['meta']], ['t' => 'set_theme', 'patch' => $doc['theme']]];
        foreach ($doc['nodes'] as $node) {
            $ops[] = ['t' => 'insert_node', 'node' => $node];
        }
        $applied = json_decode($tools->call('cms_apply', ['basedOn' => $read['revision'], 'ops' => $ops]), true, flags: JSON_THROW_ON_ERROR);
        if (($applied['isError'] ?? false) === true) {
            throw new \RuntimeException('The fake CMS batch was refused.');
        }
        if ($this->finish) {
            $tools->call('cms_finish', ['basedOn' => $applied['revision']]);
        }
        $usage = ['prompt_tokens' => 100, 'completion_tokens' => 200];
        $budget->record(0.02, $usage);
        $this->afterBuild?->__invoke();

        return $usage;
    }

    public function review(int $laneId, LabTest $test, SiteReviewEvidence $evidence, string $model, SiteCallBudget $budget): SiteVerdict
    {
        $budget->admit(0.2);
        $this->reviewCalls++;
        $this->seen = $evidence;
        $budget->record(0.01, ['completion_tokens' => 100]);
        if ($this->reviewAnswer !== null) {
            return ($this->reviewAnswer)($laneId, $test, $evidence);
        }

        return SiteVerdict::judged(array_fill_keys(array_keys(SiteVerdict::WEIGHTS), 90), [], [], 'Test-only verdict.');
    }
}
