<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Lab\RunLog;
use App\Lab\Sites\Charlotte\SiteCharlotteBuilder;
use App\Lab\Tests\LabTest;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Contracts\CallCostObserver;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\StructuredSchemaViolation;
use UnexpectedValueException;

/** Published harness owns every model/tool turn and calls the durable observer. */
final class HarnessSiteModels implements SiteModelGateway
{
    public function __construct(private readonly SiteHarnessContexts $contexts = new SiteHarnessContexts) {}

    public static function ready(): bool
    {
        return is_subclass_of(SiteBudgetObserver::class, CallCostObserver::class);
    }

    public function build(int $laneId, LabTest $test, string $model, SiteCallBudget $budget, string $guidance = '', ?RunLog $log = null): array
    {
        return app(SiteCharlotteBuilder::class)->build($laneId, $test, $model, $budget, $guidance, $log);
    }

    public function review(int $laneId, LabTest $test, SiteReviewEvidence $evidence, string $model, SiteCallBudget $budget): SiteVerdict
    {
        try {
            $schema = SiteReview::schema();
            [$session, $run] = SiteHarnessSessions::open('site_reviewer', $model, $budget, $this->contexts, $laneId, $schema);
            $answer = app(AgentRuntime::class)->sendStructured($session, SiteReview::prompt($test, $evidence), $schema,
                toolNames: [], context: $run, additionalContent: $evidence->images());

            return SiteReview::parse($answer->structured(), $answer->response->usage->toArray());
        } catch (RunNotPermitted $error) {
            throw new SiteBudgetRefused($error->code());
        } catch (StructuredSchemaViolation) {
            throw new UnexpectedValueException('The site reviewer answered outside its schema.');
        }
    }
}
