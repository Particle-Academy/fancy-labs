<?php

declare(strict_types=1);

namespace App\Lab\Advisor;

use RuntimeException;

/** Credential transport to the isolated showcase's own Harness, never a model client. */
final class AdvisorProviderEnvironment
{
    public static function forRun(int $runId): array
    {
        AdvisorPaidGrant::assertForRun($runId);
        $key = config('prism.providers.anthropic.api_key');
        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('No provider credential is configured for the authorized advisor run.');
        }

        return ['ADVISOR_LAB_PROVIDER_KEY' => $key];
    }
}
