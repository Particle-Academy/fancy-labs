<?php

declare(strict_types=1);

namespace App\Lab\Judging\Panel;

/** One configured judge (config/judging.php `judges`). */
final class JudgeSpec
{
    public function __construct(
        public readonly string $id,
        public readonly string $provider,
        public readonly string $model,
        public readonly string $family,
        public readonly ?float $temperature,
        public readonly int $maxTokens,
    ) {}

    public static function find(string $id): self
    {
        $c = config('judging.judges.'.$id);
        if (! is_array($c) || ! isset($c['provider'], $c['model'], $c['family'])) {
            throw new PanelRefused("No judge '{$id}' is configured.");
        }

        return new self($id, (string) $c['provider'], (string) $c['model'], self::family((string) $c['family'], isset($c['line']) ? (string) $c['line'] : null),
            isset($c['temperature']) ? (float) $c['temperature'] : null, (int) ($c['max_tokens'] ?? 1024));
    }

    /** The family under the recorded rule (config judging.family_rule). */
    public static function family(string $vendor, ?string $line): string
    {
        return config('judging.family_rule.granularity') === 'model_line' && $line !== null && $line !== '' ? "{$vendor}/{$line}" : $vendor;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'provider' => $this->provider, 'model' => $this->model, 'family' => $this->family,
            'temperature' => $this->temperature, 'max_tokens' => $this->maxTokens];
    }
}
