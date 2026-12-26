<?php

declare(strict_types=1);

namespace App\Lab\Judging\Panel;

use Prism\Prism\Schema\ObjectSchema;

/**
 * Everything one judge call carries, and nothing else. There is no field for a
 * transcript, a DONE message, a prior score or another judge: the sanitary
 * context is enforced by what this object can hold, not by remembering to
 * leave things out.
 */
final class JudgeCall
{
    /**
     * @param  list<string>  $images  artifact names, in the order attached
     * @param  array<string,string>  $imagePaths  name => absolute path
     * @param  array<string,string>  $artifactHashes  every input's sha256, by name
     */
    public function __construct(
        public readonly JudgeSpec $judge,
        public readonly string $criterion,
        public readonly string $unit,
        public readonly string $variant,
        public readonly int $repeat,
        public readonly string $templateId,
        public readonly string $system,
        public readonly string $prompt,
        public readonly array $images,
        public readonly array $imagePaths,
        public readonly ObjectSchema $schema,
        public readonly array $artifactHashes,
        public readonly string $promptHash,
        public readonly bool $itemized,
        // Template v2: short id => internal artifact name, the ids a quote may
        // come from, and those artifacts' text (to verify a quote is really there).
        public readonly array $idMap = [],
        public readonly bool $quotes = false,
        public readonly array $quoteTexts = [],
    ) {}
}
