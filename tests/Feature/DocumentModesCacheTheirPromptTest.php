<?php

declare(strict_types=1);

namespace Tests\Feature;

use Prism\Harness\Modes\ModeRegistry;
use Tests\TestCase;

/**
 * A document build caches its prompt.
 *
 * A build is a short tool loop (read the schema, write, maybe rewrite after a
 * lint), and every turn resends the system prompt, the skill, the tool
 * definitions and every earlier turn. Without caching, the input tokens of a
 * four-call deck build were 97K and the build cost $0.42 against a $1 ceiling
 * -- with zero cache reads, because nothing asked for any. Automatic prompt
 * caching (a request-level `cache_control`) bills the repeated prefix at a
 * tenth after the first turn. Other providers ignore the key.
 */
final class DocumentModesCacheTheirPromptTest extends TestCase
{
    public function test_every_document_mode_asks_for_prompt_caching(): void
    {
        foreach (['docs_workbook', 'docs_deck', 'docs_document'] as $name) {
            $mode = app(ModeRegistry::class)->resolve($name);

            $this->assertSame(['type' => 'ephemeral'], $mode->providerOptions['cache_control'] ?? null, "{$name} does not cache its prompt.");
        }
    }
}
