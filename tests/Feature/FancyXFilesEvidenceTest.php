<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LaravelHost\FancyXFilesChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FancyXFilesEvidenceTest extends TestCase
{
    public function test_a_real_sanitized_http_capture_passes_all_nine_independent_checks(): void
    {
        $result = FancyXFilesChecks::evaluate($this->capture());
        $this->assertSame([], $result['failures']);
        $this->assertCount(9, $result['steps']);
    }

    public static function brokenEvidence(): array
    {
        return [
            'static robots' => ['robots', 'live.files.robots.body', "User-agent: *\nDisallow:\n"],
            'protected path allowed' => ['protected-paths', 'live.protected.*./admin.answer.allowed', true],
            'missing security contact' => ['security', 'live.files.security.body', "Expires: 2099-01-01T00:00:00Z\n"],
            'wrong public index' => ['llms', 'live.files.llms.body', '# Wrong index'],
            'private sitemap' => ['sitemap', 'live.files.sitemap.body', '<urlset/>'],
            'injected line' => ['line-breaks', 'live.lines.robots-agent.crlf.answer.body', "User-agent: alpha Injected: yes\r\nInjected: yes\n"],
            'hostile fail open' => ['hostile-matcher', 'live.policies.many-stars-match.answer.allowed', true],
            'hostile stalled' => ['hostile-matcher', 'live.policies.many-stars-match.answer.elapsed_ms', 1000],
            'host did not boot' => ['host-boots', 'host_boots.health_page', false],
            'wrong provenance' => ['versions', 'inproc.versions.fancy-x-files.installed', false],
        ];
    }

    #[DataProvider('brokenEvidence')]
    public function test_bad_evidence_never_passes_the_corresponding_check(string $check, string $path, mixed $bad): void
    {
        $capture = $this->capture();
        $cursor = &$capture;
        foreach (explode('.', $path) as $key) {
            $this->assertArrayHasKey($key, $cursor, 'The control must mutate an observation that really exists.');
            $cursor = &$cursor[$key];
        }
        $cursor = $bad;
        $this->assertContains($check, array_column(FancyXFilesChecks::evaluate($capture)['failures'], 'check'));
    }

    public function test_missing_http_evidence_is_not_a_pass(): void
    {
        $capture = $this->capture();
        $capture['live'] = [];
        $checks = array_column(FancyXFilesChecks::evaluate($capture)['failures'], 'check');
        foreach (array_slice(FancyXFilesChecks::STEPS, 0, 7) as $step) {
            $this->assertContains($step, $checks);
        }
    }

    private function capture(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/laravel-host/fancy-x-files/run-good.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
