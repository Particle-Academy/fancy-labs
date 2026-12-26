<?php

declare(strict_types=1);

namespace App\Lab\Judging\Panel;

/** What came back from one judge call, as the provider reported it. */
final class JudgeAnswer
{
    /** @param array<string,mixed> $structured */
    public function __construct(
        public readonly array $structured,
        public readonly ?int $inputTokens,
        public readonly ?int $outputTokens,
        public readonly ?float $costUsd,
        public readonly int $latencyMs,
        public readonly string $modelId,
        public readonly ?string $harnessVersion = null,
        public readonly ?int $cacheReadTokens = null,
        public readonly ?int $cacheWriteTokens = null,
    ) {}
}
