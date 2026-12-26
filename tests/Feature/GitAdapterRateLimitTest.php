<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\GitAdapter\GitAdapterChecks;
use App\Lab\GitAdapter\GitAdapterScenarios;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class GitAdapterRateLimitTest extends TestCase
{
    private const PRIMARY = 'primary-rate-limit-403';

    private const SECONDARY = 'secondary-rate-limit-403';

    /** The pre-299 committed document, normalized to LF for Windows/Linux. */
    private const LEGACY_SHA256 = '9615a1edab96a7500f9c56a289bf81a1d44a8543984b34c347685127d2d0119f';

    public function test_current_github_spec_distinguishes_primary_secondary_and_plain_403(): void
    {
        $this->assertSame(2, GitAdapterScenarios::load()['version']);
        $cases = array_column(GitAdapterScenarios::all('github'), null, 'id');
        foreach ([self::PRIMARY, self::SECONDARY] as $id) {
            $this->assertArrayHasKey($id, $cases);
            $this->assertSame(403, $cases[$id]['routes'][0]['status']);
            $this->assertSame('rate_limited', $cases[$id]['expect']['error']['code']);
            $this->assertSame(['GET' => 1], $cases[$id]['expect']['requests']);
            $this->assertTrue($cases[$id]['bounded']);
        }
        $this->assertSame('0', $cases[self::PRIMARY]['routes'][0]['headers']['x-ratelimit-remaining']);
        $this->assertSame('120', $cases[self::SECONDARY]['routes'][0]['headers']['retry-after']);
        $this->assertNotSame('0', $cases[self::SECONDARY]['routes'][0]['headers']['x-ratelimit-remaining']);
        $this->assertSame(403, $cases['error-403']['routes'][0]['status']);
        $this->assertSame('auth', $cases['error-403']['expect']['error']['code']);
        $this->assertArrayNotHasKey('retry-after', $cases['error-403']['routes'][0]['headers'] ?? []);
    }

    public function test_original_scenario_document_is_preserved_for_historical_captures(): void
    {
        $file = base_path('lanes/git-adapter/scenarios-v1.json');
        $this->assertFileExists($file);
        $this->assertSame(self::LEGACY_SHA256, hash('sha256', str_replace("\r\n", "\n", file_get_contents($file))));
        $this->assertSame(1, GitAdapterScenarios::load(1)['version']);
        $this->assertNotContains(self::PRIMARY, array_column(GitAdapterScenarios::all('github', 1), 'id'));
    }

    public static function otherProviders(): array
    {
        return ['gitlab' => ['gitlab'], 'bitbucket' => ['bitbucket']];
    }

    #[DataProvider('otherProviders')]
    public function test_other_provider_contracts_keep_plain_403_auth_and_429_rate_limit(string $provider): void
    {
        $cases = array_column(GitAdapterScenarios::all($provider), null, 'id');
        $this->assertArrayNotHasKey(self::PRIMARY, $cases);
        $this->assertArrayNotHasKey(self::SECONDARY, $cases);
        $this->assertSame('auth', $cases['error-403']['expect']['error']['code']);
        $this->assertSame(429, $cases['rate-limit-long']['routes'][0]['status']);
        $this->assertSame('rate_limited', $cases['rate-limit-long']['expect']['error']['code']);
    }

    public static function classifications(): array
    {
        return [
            'rate limits and ordinary forbidden are correctly distinct' => [null, null],
            'primary wrongly reported as authentication' => [self::PRIMARY, 'auth'],
            'secondary wrongly reported as authentication' => [self::SECONDARY, 'auth'],
            'ordinary forbidden wrongly reported as rate limiting' => ['error-403', 'rate_limited'],
        ];
    }

    #[DataProvider('classifications')]
    public function test_each_classification_is_judged_without_blessing_its_twin(?string $wrongId, ?string $wrongCode): void
    {
        // Explicitly synthetic mutants for the new classification boundary.
        // The historical capture file stays unchanged; this is not a new real run.
        $run = $this->historical();
        $run['scenario_version'] = 2;
        foreach (['js', 'php'] as $twin) {
            foreach ([self::PRIMARY => 'rate_limited', self::SECONDARY => 'rate_limited', 'error-403' => 'auth'] as $id => $code) {
                $run['twins'][$twin]['results'][$id] = ['outcome' => 'error', 'error' => ['code' => $id === $wrongId ? $wrongCode : $code], 'ms' => 0];
                if ($id !== 'error-403') {
                    $run['requests'][] = ['kind' => 'request', 'twin' => $twin, 'scenario' => $id, 'method' => 'GET',
                        'path' => '/api/v3/repos/octo/app', 'outside' => false, 'route' => 0, 'status' => 403];
                }
            }
        }
        $relevant = array_values(array_filter(GitAdapterChecks::evaluate($run, 'github')['findings'],
            static fn (array $f): bool => in_array($f['scenario'], [self::PRIMARY, self::SECONDARY, 'error-403'], true)));
        $keys = array_map(static fn (array $f): string => $f['check'].':'.$f['twin'].':'.$f['scenario'], $relevant);
        sort($keys);
        $this->assertSame($wrongId === null ? [] : ['error-mapping:js:'.$wrongId, 'error-mapping:php:'.$wrongId], $keys);
    }

    public function test_legacy_capture_is_not_retroactively_charged_for_new_scenarios(): void
    {
        $run = $this->historical();
        $this->assertArrayNotHasKey('scenario_version', $run);
        $findings = GitAdapterChecks::evaluate($run, 'github')['findings'];
        $this->assertSame([], array_values(array_filter($findings,
            static fn (array $f): bool => in_array($f['scenario'], [self::PRIMARY, self::SECONDARY], true))));
    }

    public function test_unknown_scenario_version_is_refused_instead_of_silently_judged(): void
    {
        $run = $this->historical();
        $run['scenario_version'] = 999;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported git-adapter scenario version');
        GitAdapterChecks::evaluate($run, 'github');
    }

    private function historical(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/git-adapter/run-github-good.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
