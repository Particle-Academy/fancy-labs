<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\LaravelHost\FmsHttpChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FmsHttpCapture;

final class FmsHttpChecksTest extends TestCase
{
    public function test_the_independent_http_observations_pass_exactly_eight_checks(): void
    {
        $result = FmsHttpChecks::evaluate(FmsHttpCapture::good());
        $this->assertCount(8, $result['steps']);
        $this->assertSame([], $result['failures']);
        $this->assertSame(array_fill(0, 8, true), array_column($result['steps'], 'pass'));
    }

    public static function faults(): array
    {
        return [
            'allowed subject refused' => ['allow', 'middleware-allow'],
            'denied subject allowed' => ['deny', 'middleware-deny'],
            'denial leaks another feature' => ['leak', 'middleware-deny'],
            'remaining does not decrement' => ['decrement', 'quota-serial'],
            'exhausted write accepted' => ['overrun', 'zero-entitlement'],
            'zero quota removes entitlement' => ['entitlement', 'zero-entitlement'],
            'another subject takes the first quota' => ['isolation', 'subject-isolation'],
            'root loaded without calls' => ['execution', 'own-execution'],
            'not a real framework health response' => ['health', 'host-boots'],
            'package absent' => ['version', 'versions'],
        ];
    }

    #[DataProvider('faults')]
    public function test_a_single_broken_observation_fails_its_own_check(string $fault, string $check): void
    {
        $capture = FmsHttpCapture::good();
        match ($fault) {
            'allow' => $capture['live']['allowed']['status'] = 403,
            'deny' => $capture['live']['denied'] = FmsHttpCapture::response(200, ['reports' => ['example-report']]),
            'leak' => $capture['live']['denied'] = FmsHttpCapture::response(403, ['message' => 'Denied reports', 'features' => ['reports'], 'exports' => ['enabled' => true]]),
            'decrement' => $capture['live']['quota'][2] = FmsHttpCapture::quota('one', 2, true),
            'overrun' => $capture['live']['exhausted']['status'] = 200,
            'entitlement' => $capture['live']['exhausted'] = FmsHttpCapture::response(403, ['subject' => 'one', 'remaining' => 0, 'can_access' => false, 'is_entitled' => false, 'can_consume' => false]),
            'isolation' => $capture['live']['other_before'] = FmsHttpCapture::quota('two', 0, false),
            'execution' => $capture['execution'] = ['methods' => [], 'records' => 0],
            'health' => $capture['host_boots']['health_page'] = false,
            'version' => $capture['versions']['installed'] = false,
        };

        $result = FmsHttpChecks::evaluate($capture);
        $this->assertSame([$check], array_column($result['failures'], 'check'));
    }

    public function test_a_partial_or_non_zero_driver_never_passes_as_execution(): void
    {
        foreach ([['complete' => false], ['driver_exit' => 9], ['errors' => ['driver interrupted']]] as $bad) {
            $result = FmsHttpChecks::evaluate(array_replace(FmsHttpCapture::good(), $bad));
            $this->assertContains('own-execution', array_column($result['failures'], 'check'));
        }
    }

    public function test_missing_observations_cannot_become_an_unknown_or_a_pass(): void
    {
        $result = FmsHttpChecks::evaluate([]);
        $this->assertCount(8, $result['failures']);
        $this->assertNotContains(true, array_column($result['steps'], 'pass'));
        $this->assertNotContains(true, array_column($result['steps'], 'unknown'));
    }

    public function test_the_candidate_refusal_is_visible_in_the_versions_step(): void
    {
        $result = FmsHttpChecks::evaluate(FmsHttpCapture::good(), 'The selected FMS candidate bytes differ.');
        $this->assertSame(['versions'], array_column($result['failures'], 'check'));
        $this->assertStringContainsString('candidate bytes', $result['failures'][0]['detail']);
    }
}
