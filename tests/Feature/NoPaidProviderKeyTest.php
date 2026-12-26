<?php

declare(strict_types=1);
use Tests\Support\ProviderKeys;
use Tests\TestCase;

uses(TestCase::class);

/*
 * The suite must never be able to pay a provider. LabRuns::adhoc() dispatches
 * a lane on the sync test queue, so one test that forgot Queue::fake() reached
 * api.anthropic.com with the real .env key (2026-11-13). phpunit.xml forces the
 * keys empty and TestCase re-blanks them on every app boot; this holds them there.
 *
 * The assertion compares a list of SAFE descriptions, never the key itself: the
 * first version compared the raw value, so its failure message printed the
 * real key into the suite output (2026-11-17).
 */
it('runs with no real provider key', function (): void {
    expect(ProviderKeys::leaks((array) config('prism.providers'), fn (string $name) => env($name)))->toBe([]);
});

/*
 * The 2026-11-17 leak: a test UNSET the key, and the next app boot read it from
 * .env. TestCase now blanks before every boot. (Only meaningful where a .env
 * holds a key: on CI there is none, so this passes either way there.)
 */
it('keeps the key blank across a reboot after a test unset it', function (): void {
    putenv('ANTHROPIC_API_KEY');
    unset($_ENV['ANTHROPIC_API_KEY'], $_SERVER['ANTHROPIC_API_KEY']);

    $this->refreshApplication();

    expect(ProviderKeys::leaks((array) config('prism.providers'), fn (string $name) => env($name)))->toBe([]);
});
