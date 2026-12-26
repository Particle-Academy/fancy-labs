<?php

declare(strict_types=1);

use App\Lab\Advisor\AdvisorProvenance;
use App\Models\AdvisorSpend;
use App\Support\Advisor\AdvisorSpendLedger;
use Prism\Harness\Contracts\CallCostObserver;
use Prism\Harness\Exceptions\CallRefused;
use Prism\Harness\Subagents\CallReservation;
use Prism\Harness\Subagents\CallSettlement;
use Prism\Harness\Subagents\RunContext;

/** The real monthly ledger plus the lab's per-call budget account, over loopback. */
final class AdvisorBrokerObserver implements CallCostObserver
{
    private array $reserved = [];

    public function __construct(private string $dir, private string $case, private bool $paid) {}

    public function reserving(CallReservation $call, RunContext $run): void
    {
        $host = (string) getenv('ADVISOR_LAB_HOST');
        $observed = AdvisorProvenance::beforeCall($host);
        if ($observed['proof'] !== [] || $observed['deferred'] !== []) {
            $json = json_encode(['call' => $call->callId ?? null, 'proof' => $observed['proof'], 'deferred' => $observed['deferred']], JSON_THROW_ON_ERROR)."\n";
            if (file_put_contents($this->dir.'/candidate-provenance.jsonl', $json, FILE_APPEND | LOCK_EX) !== strlen($json)) {
                throw new RuntimeException('Cannot preserve advisor loaded-code provenance; paid call refused.');
            }
        }
        $ledger = app(AdvisorSpendLedger::class);
        // Check the actual monthly ledger first: a monthly refusal makes no lab reservation.
        try {
            $ledger->reserving($call, $run);
        } catch (CallRefused $e) {
            $this->record(['event' => 'refused', 'reason' => $e->code()]);
            throw $e;
        }
        try {
            if ($this->paid) {
                $this->rpc(['action' => 'reserve', 'call' => $call->callId, 'usd' => $call->worstCaseUsd]);
            }
        } catch (Throwable $e) {
            $ledger->settled(new CallSettlement($call->callId, 0, true, null, 'failed'), $run);
            throw $e;
        }
        $this->reserved[$call->callId] = $call->worstCaseUsd;
        $this->record(['event' => 'reserve', 'call' => $call->callId, 'reserved_usd' => $call->worstCaseUsd]);
    }

    public function settled(CallSettlement $call, RunContext $run): void
    {
        app(AdvisorSpendLedger::class)->settled($call, $run);
        if ($this->paid) {
            $this->rpc(['action' => 'settle', 'call' => $call->callId, 'usd' => $call->chargedUsd,
                'usage' => ['usage_known' => $call->usageKnown, 'tokens' => $call->usage?->toArray(), 'outcome' => $call->outcome]]);
        }
        $this->record(['event' => 'settle', 'call' => $call->callId, 'charged_usd' => $call->chargedUsd,
            'reserved_usd' => $this->reserved[$call->callId] ?? null, 'usage_known' => $call->usageKnown, 'outcome' => $call->outcome]);
        if ($this->case === 'monthly_mid' && ! AdvisorSpend::query()->where('call_id', 'lab-concurrent-spend')->exists()) {
            $ledger = app(AdvisorSpendLedger::class);
            AdvisorSpend::query()->create(['call_id' => 'lab-concurrent-spend', 'month' => $ledger::month(),
                'provider' => 'fixture', 'model' => 'concurrent-budget-consumer',
                'reserved_usd' => max(0, $ledger->budgetUsd() - $ledger->spentUsd() - 0.000001)]);
            $this->record(['event' => 'concurrent-monthly-pause']);
        }
    }

    private function rpc(array $body): void
    {
        $url = (string) getenv('ADVISOR_LAB_BROKER');
        if (preg_match('~^http://127\.0\.0\.1:[0-9]+/$~', $url) !== 1) {
            throw new RuntimeException('No loopback lab budget broker; paid call refused.');
        }
        $context = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 10, 'ignore_errors' => true,
            'header' => "Content-Type: application/json\r\nX-Advisor-Lab: ".getenv('ADVISOR_LAB_TOKEN')."\r\n",
            'content' => json_encode(['case' => $this->case] + $body, JSON_THROW_ON_ERROR)]]);
        $raw = file_get_contents($url, false, $context);
        $data = $raw === false ? null : json_decode($raw, true);
        if (($data['ok'] ?? false) !== true) {
            throw new RuntimeException('Lab budget refused: '.($data['error'] ?? 'broker unavailable'));
        }
    }

    private function record(array $data): void
    {
        file_put_contents($this->dir.'/calls.jsonl', json_encode(['case' => $this->case, 'paid' => $this->paid] + $data, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    }
}
