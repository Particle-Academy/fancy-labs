<?php

declare(strict_types=1);

namespace App\Lab\Judging\Panel;

use App\Lab\Docs\SpendLedger;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteHarnessContexts;
use App\Lab\Sites\SiteSpendBudget;
use App\Lab\Sites\SiteStructuredSchema;
use App\Models\User;
use Composer\InstalledVersions;
use Illuminate\Support\Facades\DB;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\StructuredSchemaViolation;
use Prism\Harness\Facades\PrismHarness;
use Prism\Prism\ValueObjects\Media\Image;
use RuntimeException;
use Throwable;

/**
 * The paid path: each judge call goes through prism-harness, in the
 * `site_judge` mode, with the lab's durable spend account (SiteSpendBudget,
 * purpose `site_judge`, under the sites session cap) admitting a priced worst
 * case before the provider is reached and settling the reported cost after.
 *
 * SANITARY by construction: every call opens a NEW harness session with a
 * fresh random scope, so no thread, memory or earlier answer can be in its
 * context. It carries no tools.
 *
 * Anthropic only, for the same reason SiteBudgetObserver is: the lab prices no
 * other provider. A judge from another family is refused here, by name.
 */
final class HarnessJudgeGateway implements JudgeGateway
{
    public function __construct(private readonly SiteHarnessContexts $contexts = new SiteHarnessContexts, private readonly SpendLedger $ledger = new SpendLedger) {}

    public function name(): string
    {
        return 'harness';
    }

    public function spends(): bool
    {
        return true;
    }

    public function answer(JudgeCall $call, array $account): JudgeAnswer
    {
        if ($call->judge->provider !== 'anthropic') {
            throw new PanelRefused("Judge {$call->judge->id} is {$call->judge->provider}: the lab's spend ledger prices Anthropic only.");
        }
        $session = (string) ($account['ledger_session'] ?? '');
        if ($session === '') {
            throw new PanelRefused('A paid judge call needs its pass\'s ledger session.');
        }
        SiteStructuredSchema::assertSupported($call->schema);
        $budget = new SiteSpendBudget($session, $account['subject'], $call->judge->model, 'site_judge', $this->ledger);
        $before = (int) DB::table('spend_ledger')->max('id');
        $t0 = hrtime(true);
        try {
            $definitionSteps = (int) config('prism-harness.agent.modes.site_judge.max_steps', 1);
            $run = $this->contexts->forAccount($budget, maxSteps: $definitionSteps, maxOutput: min(4096, $call->judge->maxTokens),
                providerOptions: (array) config('prism-harness.agent.modes.site_judge.provider_options', []));
            $participant = User::firstOrCreate(['email' => 'lab@flabs.local'], ['name' => 'flabs lab runner', 'password' => bcrypt(bin2hex(random_bytes(16)))]);
            $harness = PrismHarness::session($participant, 'judging:'.bin2hex(random_bytes(12)))
                ->usingMode('site_judge')->usingProvider('anthropic')->usingModel($call->judge->model);
            $images = array_map(static fn (string $path): Image => Image::fromRawContent((string) file_get_contents($path), 'image/png'), array_values($call->imagePaths));
            $response = app(AgentRuntime::class)->sendStructured($harness, $call->prompt, $call->schema, toolNames: [], context: $run, additionalContent: $images);
        } catch (RunNotPermitted $e) {
            throw new SiteBudgetRefused($e->code());
        } catch (StructuredSchemaViolation) {
            throw new RuntimeException('The judge answered outside its schema.');
        }
        $usage = $response->response->usage;
        // This call's own settlement: its model's rows written during the call,
        // never an expired reservation of an earlier call settled meanwhile.
        $cost = 0.0;
        foreach (DB::table('spend_ledger')->where('session', $session)->where('id', '>', $before)->where('model', $call->judge->model)->get(['cost_usd', 'usage']) as $r) {
            if ((json_decode($r->usage, true)['settlement'] ?? null) !== 'expired_reserved_maximum') {
                $cost += (float) $r->cost_usd;
            }
        }

        return new JudgeAnswer($response->structured(), $usage->promptTokens, $usage->completionTokens,
            round($cost, 6), (int) ((hrtime(true) - $t0) / 1_000_000),
            (string) ($response->response->meta->model ?? ''), self::version(), $usage->cacheReadInputTokens, $usage->cacheWriteInputTokens);
    }

    public static function version(): ?string
    {
        try {
            return InstalledVersions::getPrettyVersion('particle-academy/prism-harness');
        } catch (Throwable) {
            return null;
        }
    }
}
