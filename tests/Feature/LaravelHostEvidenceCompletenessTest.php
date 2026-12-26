<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LaravelHost\FancyLiveChecks;
use App\Lab\LaravelHost\FancyMlmChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Corrupted-evidence mutants; the original captured fixtures stay unchanged. */
final class LaravelHostEvidenceCompletenessTest extends TestCase
{
    public static function missingLiveEvidence(): array
    {
        return ['missing response collection' => ['bodies', false], 'empty response collection' => ['bodies', true], 'missing log evidence' => ['log', false]];
    }

    #[DataProvider('missingLiveEvidence')]
    public function test_secret_hygiene_cannot_pass_without_its_live_evidence(string $field, bool $empty): void
    {
        $run = $this->capture('fancy-live');
        $this->assertSame([], FancyLiveChecks::evaluate($run)['failures']);
        if ($empty) {
            $run['live'][$field] = [];
        } else {
            unset($run['live'][$field]);
        }
        $this->assertSame(['secret-hygiene'], array_column(FancyLiveChecks::evaluate($run)['failures'], 'check'), 'Missing evidence is not proof that a secret stayed private.');
    }

    public function test_missing_reward_amount_cannot_pass_via_a_nan_comparison(): void
    {
        $run = $this->capture('fancy-mlm');
        $this->assertSame([], FancyMlmChecks::evaluate($run)['failures']);
        $this->assertArrayHasKey('amount', $run['inproc']['scenarios']['math-unilevel']['rewards'][0]);
        unset($run['inproc']['scenarios']['math-unilevel']['rewards'][0]['amount']);
        $this->assertSame(['commission-math'], array_column(FancyMlmChecks::evaluate($run)['failures'], 'check'), 'A correct ledger cannot substitute for an unobserved reward amount.');
    }

    private function capture(string $lane): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/laravel-host/'.$lane.'/run-good.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
