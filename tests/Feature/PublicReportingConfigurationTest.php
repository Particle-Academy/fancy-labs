<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class PublicReportingConfigurationTest extends TestCase
{
    public function test_missing_local_data_never_defaults_to_an_issue_repository_or_agent(): void
    {
        $this->withConfig(null, [], function (array $config): void {
            $this->assertSame('', $config['issue_repo']);
            $this->assertSame('', $config['feedback_agent']);
            $this->assertSame('', $config['review_agent_id']);
            $this->assertSame('', $config['genie_mcp_url']);
        });
    }

    public function test_private_destinations_survive_configuration_caching_without_the_file(): void
    {
        $this->withConfig(['issue_repo' => 'example-owner/private-reports', 'feedback_agent' => 'example:reviewer'], [], function (array $config, string $path): void {
            $cached = unserialize(serialize($config));
            File::delete($path);
            $this->assertSame('example-owner/private-reports', $cached['issue_repo']);
            $this->assertSame('example:reviewer', $cached['feedback_agent']);
        });
    }

    public function test_environment_destinations_override_private_destinations(): void
    {
        $this->withConfig(['issue_repo' => 'example-owner/private-reports', 'feedback_agent' => 'example:reviewer'], [
            'FLABS_ISSUE_REPO' => 'example-owner/explicit-reports', 'FLABS_FEEDBACK_AGENT' => 'example:other-reviewer',
        ], function (array $config): void {
            $this->assertSame('example-owner/explicit-reports', $config['issue_repo']);
            $this->assertSame('example:other-reviewer', $config['feedback_agent']);
        });
    }

    public function test_explicit_empty_environment_values_disable_private_destinations(): void
    {
        $this->withConfig(['issue_repo' => 'example-owner/private-reports', 'feedback_agent' => 'example:reviewer'], [
            'FLABS_ISSUE_REPO' => '', 'FLABS_FEEDBACK_AGENT' => '',
        ], function (array $config): void {
            $this->assertSame('', $config['issue_repo']);
            $this->assertSame('', $config['feedback_agent']);
        });
    }

    private function withConfig(?array $local, array $environment, callable $assert): void
    {
        $path = storage_path('framework/testing/reporting-config-'.bin2hex(random_bytes(6)).'.json');
        File::ensureDirectoryExists(dirname($path));
        if ($local !== null) {
            File::put($path, json_encode($local, JSON_THROW_ON_ERROR));
        }
        $old = [];
        foreach (['FLABS_LOCAL_CONFIG', 'FLABS_ISSUE_REPO', 'FLABS_FEEDBACK_AGENT', 'FLABS_REVIEW_AGENT_ID', 'FLABS_GENIE_MCP_URL'] as $key) {
            $old[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            $value = $key === 'FLABS_LOCAL_CONFIG' ? $path : ($environment[$key] ?? null);
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv($key.'='.$value);
                $_ENV[$key] = $_SERVER[$key] = $value;
            }
        }
        try {
            $assert(require config_path('flabs.php'), $path);
        } finally {
            foreach ($old as $key => [$process, $env, $server]) {
                $process === false ? putenv($key) : putenv($key.'='.$process);
                foreach (['_ENV' => $env, '_SERVER' => $server] as $name => $value) {
                    if ($value === null) {
                        unset($GLOBALS[$name][$key]);
                    } else {
                        $GLOBALS[$name][$key] = $value;
                    }
                }
            }
            File::delete($path);
        }
    }
}
