<?php

declare(strict_types=1);

use Tests\Support\ProviderKeys;

/*
 * The guard that catches a leaked provider key must never print it. A synthetic
 * key stands in for the real one: the description may name where it was, its
 * length and an "sk-***" mask, and nothing else.
 */
it('describes a leaked key without ever including it', function (): void {
    $synthetic = 'sk-ant-api03-SYNTHETICabcdefghijklmnopqrstuvwxyz0123456789';
    $leaks = ProviderKeys::leaks(
        ['anthropic' => ['api_key' => $synthetic], 'openai' => ['api_key' => '']],
        fn (string $name) => $name === 'ANTHROPIC_API_KEY' ? $synthetic : '',
    );

    expect($leaks)->toHaveCount(2);
    foreach ($leaks as $leak) {
        expect(str_contains($leak, 'SYNTHETIC'))->toBeFalse()
            ->and(str_contains($leak, 'sk-***'))->toBeTrue()
            ->and(str_contains($leak, (string) strlen($synthetic)))->toBeTrue();
    }
});

it('treats empty values and deliberate fixtures as safe', function (): void {
    expect(ProviderKeys::looksReal(''))->toBeFalse()
        ->and(ProviderKeys::looksReal(null))->toBeFalse()
        ->and(ProviderKeys::looksReal('offline-fixture'))->toBeFalse()
        ->and(ProviderKeys::looksReal('sk-ant-must-not-leak'))->toBeFalse()
        ->and(ProviderKeys::looksReal('sk-ant-api03-SYNTHETIC'))->toBeTrue();
});

it('blanks rather than unsets, so Dotenv cannot refill a key from .env', function (): void {
    $saved = [getenv('ANTHROPIC_API_KEY'), $_ENV['ANTHROPIC_API_KEY'] ?? null, $_SERVER['ANTHROPIC_API_KEY'] ?? null];
    try {
        putenv('ANTHROPIC_API_KEY');
        unset($_ENV['ANTHROPIC_API_KEY'], $_SERVER['ANTHROPIC_API_KEY']);

        ProviderKeys::blankEnvironment();

        expect(getenv('ANTHROPIC_API_KEY'))->toBe('')
            ->and($_ENV['ANTHROPIC_API_KEY'])->toBe('')
            ->and($_SERVER['ANTHROPIC_API_KEY'])->toBe('');
    } finally {
        ProviderKeys::blankEnvironment();
    }
});
