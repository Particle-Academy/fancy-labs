<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\UsedPackages;
use App\Lab\FeaturesPython\FeaturesChecks;
use App\Lab\FeaturesPython\FeaturesRunner;
use App\Lab\FeaturesPython\FeaturesUsage;
use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PythonBehaviourFixture;
use Tests\TestCase;

final class FeaturesPythonTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_selected_python_candidate_has_a_zero_paid_metered_consumer_lane(): void
    {
        $this->assertSame(['ecosystem' => 'pypi', 'name' => 'fancy-features', 'repo' => 'fancy-features-py'], (new CandidateInstaller)->resolve('fancy-features-py'));
        $tests = new LabTests;
        $test = $tests->findBySlug(FeaturesRunner::REFERENCE);
        $this->assertNotNull($test);
        $this->assertSame('awaiting_approval', $test['status']);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, FeaturesRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        $this->assertContains(FeaturesRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);
        $tests->approveAsAgent($test['id'], 'test', 'Zero-paid Python feature consumer');
        $plan = (new LabCertification)->plan('fancy-features-py');
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertTrue($plan['tests'][0]['applicability']['can_load']);
    }

    public function test_metered_http_observations_pass(): void
    {
        $this->assertSame([], FeaturesChecks::evaluate(self::good(), 0)['failures']);
    }

    public static function defects(): array
    {
        return [
            'over limit accepted' => [['calls', 'exhausted', 'body', 'consumed'], true],
            'denial writes usage' => [['calls', 'exhausted', 'body', 'used'], 6],
            'entitlement confused with remaining' => [['calls', 'exhausted', 'body', 'entitled'], false],
            'remaining negative' => [['calls', 'exhausted', 'body', 'remaining'], -1],
            'read mutates usage' => [['calls', 'read', 'body', 'used'], 1],
            'missing user isolation' => [['calls', 'other-user', 'body', 'used'], 6],
            'missing period isolation' => [['calls', 'other-period', 'body', 'used'], 6],
            'reset did nothing' => [['calls', 'reset', 'body', 'used'], 5],
            'reset changed another subject' => [['calls', 'reset', 'body', 'other_used'], 0],
            'unlimited confused with zero' => [['calls', 'unlimited', 'body', 'remaining'], 0],
            'guard allowed unknown' => [['calls', 'guard-denied', 'status'], 200],
            'guard lost feature identity' => [['calls', 'guard-denied', 'body', 'features'], []],
            'OR guard became AND' => [['calls', 'guard-or', 'status'], 403],
            'float accepted' => [['refusals', 'float'], null],
            'bool accepted' => [['refusals', 'bool'], null],
            'negative accepted' => [['refusals', 'negative'], null],
            'old callback accepted' => [['refusals', 'callback'], null],
            'invalid consume wrote usage' => [['calls', 'after-refusals', 'body', 'used'], 1],
            'async lost meter' => [['async', 'third'], true],
            'host left running' => [['host_stopped'], false],
        ];
    }

    #[DataProvider('defects')]
    public function test_each_broken_observation_refuses(array $path, mixed $value): void
    {
        $capture = self::good();
        $at = &$capture;
        foreach ($path as $key) {
            $at = &$at[$key];
        }
        $at = $value;
        $this->assertNotEmpty(FeaturesChecks::evaluate($capture, 0)['failures']);
    }

    public function test_partial_crashed_and_error_hosts_never_pass(): void
    {
        $this->assertNotEmpty(FeaturesChecks::evaluate([], 0)['failures']);
        $this->assertNotEmpty(FeaturesChecks::evaluate(self::good(), 7)['failures']);
        $this->assertNotEmpty(FeaturesChecks::evaluate(array_replace(self::good(), ['errors' => ['incomplete']]), 0)['failures']);
    }

    public function test_the_zero_paid_reference_never_admits_a_model_or_a_different_runtime(): void
    {
        $definition = ['lab' => 'sites', 'kind' => FeaturesRunner::KIND];
        $valid = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => FeaturesRunner::REFERENCE];
        $this->assertSame([], LaneCatalog::errors($valid, $definition));
        foreach ([['model' => 'provider-model'], ['builder' => 'model'], ['runtime' => 'node'], ['reference' => 'other-reference']] as $change) {
            $this->assertNotEmpty(LaneCatalog::errors(array_replace($valid, $change), $definition));
        }
    }

    public function test_only_executed_package_bytes_map_to_candidate_credit(): void
    {
        $root = storage_path('framework/testing/fancy-features-credit-'.bin2hex(random_bytes(5)));
        try {
            $sha = str_repeat('a', 40);
            $report = PythonBehaviourFixture::report($root, 'fancy-features', $sha, 'fancy-features-py');
            $this->assertSame([['repo' => 'fancy-features-py', 'name' => 'fancy-features', 'ecosystem' => 'pypi', 'version' => '1.2.3', 'reference' => $sha]], UsedPackages::fromPythonReport($report));
            $report['behaviour']['distributions'] = [];
            $this->assertSame([], UsedPackages::fromPythonReport($report), 'An import or version probe cannot earn this package credit.');
            $this->assertSame([], FeaturesUsage::collect(['structural' => ['outcome' => 'fail']]), 'Failed consumer behavior never earns credit.');
        } finally {
            (new SafePaths(dirname($root)))->delete($root);
        }
    }

    public function test_a_disabled_process_deadline_refuses_before_starting_any_host(): void
    {
        $root = storage_path('framework/testing/features_python-deadline-'.bin2hex(random_bytes(5)));
        config(['lab.features_python.timeout' => 0]);
        try {
            $caught = null;
            try {
                (new FeaturesRunner)->execute('not-started', $root);
            } catch (\RuntimeException $error) {
                $caught = $error;
            }
            $this->assertInstanceOf(\RuntimeException::class, $caught);
            $this->assertStringContainsString('Invalid process deadline', $caught->getMessage());
        } finally {
            (new SafePaths(dirname($root)))->delete($root);
        }
    }

    public function test_original_consumer_receipts_are_never_overwritten(): void
    {
        $root = storage_path('framework/testing/fancy-features-preserved-'.bin2hex(random_bytes(5)));
        mkdir($root, recursive: true);
        file_put_contents($root.'/sentinel', 'original');
        try {
            $caught = null;
            try {
                (new FeaturesRunner)->execute('not-started', $root);
            } catch (\RuntimeException $error) {
                $caught = $error;
            }
            $this->assertInstanceOf(\RuntimeException::class, $caught);
            $this->assertStringContainsString('preserved', $caught->getMessage());
            $this->assertSame('original', file_get_contents($root.'/sentinel'));
        } finally {
            (new SafePaths(dirname($root)))->delete($root);
        }
    }

    public static function good(): array
    {
        $meter = static fn (bool $consumed, int $used, ?int $remaining, bool $canConsume = true): array => ['status' => 200, 'body' => ['consumed' => $consumed, 'used' => $used, 'remaining' => $remaining, 'entitled' => true, 'can_consume' => $canConsume]];

        return ['schema' => 'flabs.features-python.v1', 'errors' => [], 'host_stopped' => true,
            'calls' => [
                'read' => $meter(false, 0, 5), 'consume' => $meter(true, 3, 2), 'at-limit' => $meter(true, 5, 0, false),
                'exhausted' => $meter(false, 5, 0, false), 'other-user' => $meter(true, 1, 4), 'other-period' => $meter(true, 2, 3),
                'reset' => ['status' => 200, 'body' => ['used' => 0, 'remaining' => 5, 'other_used' => 1, 'other_period_used' => 2]],
                'unlimited' => $meter(true, 100, null), 'after-refusals' => $meter(false, 0, 5),
                'guard-denied' => ['status' => 403, 'body' => ['features' => ['missing'], 'error' => 'FeatureAccessDeniedError']],
                'guard-or' => ['status' => 200, 'body' => ['allowed' => true]],
            ], 'refusals' => ['float' => 'TypeError', 'bool' => 'TypeError', 'negative' => 'ValueError', 'callback' => 'FeatureCallbackSignatureError'],
            'async' => ['first' => true, 'second' => true, 'third' => false, 'remaining' => 0, 'used' => 2, 'entitled' => true],
        ];
    }
}
