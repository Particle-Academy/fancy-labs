<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The suite must never hold a PAID provider key, and must never print one.
 *
 * 2026-11-17: a test that unset ANTHROPIC_API_KEY on tearDown left nothing for
 * Dotenv's immutable loader to respect, so every later app boot read the REAL
 * key from .env into config. The guard that caught it then printed the key in
 * its failure message. This class blanks the keys and describes a leak without
 * ever including the value: only where it was, its length and a "sk-***" mask.
 */
final class ProviderKeys
{
    /** The env names config/prism.php reads a provider key from. */
    public const ENV = [
        'ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'MISTRAL_API_KEY', 'GROQ_API_KEY',
        'XAI_API_KEY', 'GEMINI_API_KEY', 'DEEPSEEK_API_KEY', 'ELEVENLABS_API_KEY',
        'VOYAGEAI_API_KEY', 'OPENROUTER_API_KEY', 'REPLICATE_API_KEY', 'QWEN_API_KEY',
        'AZURE_AI_API_KEY', 'REQUESTY_API_KEY', 'PERPLEXITY_API_KEY', 'Z_API_KEY',
    ];

    /** Words a deliberate test fixture carries; a real key carries none of them. */
    private const FIXTURE_MARKERS = ['fixture', 'placeholder', 'must-not-leak', 'not-a-secret', 'dummy', 'fake'];

    /**
     * Blank every provider key in all three places Laravel's env repository
     * reads (putenv, $_ENV, $_SERVER). Set to EMPTY, not unset: Dotenv is
     * immutable, so an empty value is respected while an unset one is filled
     * from .env on the next app boot.
     */
    public static function blankEnvironment(): void
    {
        foreach (self::ENV as $name) {
            putenv($name.'=');
            $_ENV[$name] = '';
            $_SERVER[$name] = '';
        }
    }

    /** @param  array<string, mixed>  $providers  config('prism.providers') */
    public static function blankConfig(array $providers): array
    {
        $blank = [];
        foreach ($providers as $name => $settings) {
            if (is_array($settings) && array_key_exists('api_key', $settings)) {
                $blank["prism.providers.{$name}.api_key"] = '';
            }
        }

        return $blank;
    }

    public static function looksReal(mixed $value): bool
    {
        if (! is_string($value) || trim($value) === '') {
            return false;
        }
        $lower = strtolower($value);
        foreach (self::FIXTURE_MARKERS as $marker) {
            if (str_contains($lower, $marker)) {
                return false;
            }
        }

        return true;
    }

    /** A description safe to print: never the value, only its length and a mask. */
    public static function describe(mixed $value): string
    {
        if (! is_string($value)) {
            return 'a non-string value';
        }
        $mask = str_starts_with($value, 'sk-') ? 'sk-***' : '***';

        return 'a non-empty, non-placeholder key ('.strlen($value).' chars, '.$mask.')';
    }

    /**
     * Every real-looking provider key the process can see, described safely.
     *
     * @param  array<string, mixed>  $providers  config('prism.providers')
     * @param  callable(string): mixed  $env  reads one env name
     * @return list<string>
     */
    public static function leaks(array $providers, callable $env): array
    {
        $leaks = [];
        foreach ($providers as $name => $settings) {
            $value = is_array($settings) ? ($settings['api_key'] ?? null) : null;
            if (self::looksReal($value)) {
                $leaks[] = "config prism.providers.{$name}.api_key holds ".self::describe($value);
            }
        }
        foreach (self::ENV as $name) {
            $value = $env($name);
            if (self::looksReal($value)) {
                $leaks[] = "env {$name} holds ".self::describe($value);
            }
        }

        return $leaks;
    }
}
