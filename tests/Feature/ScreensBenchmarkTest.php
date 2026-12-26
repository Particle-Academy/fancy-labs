<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Screens\ScreensChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ScreensBenchmarkTest extends TestCase
{
    public static function observed(): array
    {
        return [
            'version' => '0.7.1', 'coverage' => ['packages' => ['@particle-academy/fancy-screens']],
            'page_errors' => [], 'console_errors' => [], 'errors' => [], 'closed' => true,
            'observations' => [
                'registry' => [['id' => 'alpha', 'title' => 'Alpha', 'lifecycle' => 'active'], ['id' => 'beta', 'title' => 'Beta', 'lifecycle' => 'active'], ['id' => 'document', 'title' => 'Document', 'lifecycle' => 'active']],
                'stores' => ['alpha.user' => ['name' => 'Ada'], 'beta.user' => ['name' => 'Bob']],
                'mount_store' => ['user' => ['name' => 'Ada']],
                'mutated' => ['alpha' => 'Grace', 'beta' => 'Bob', 'input' => 'Grace'],
                'renamed' => ['id' => 'alpha', 'title' => 'Renamed', 'name' => 'Grace'],
                'schema' => ['text' => '<img src=x onerror=alert(1)>', 'elements' => 0, 'unknown' => 'Unknown schema component: NotRegistered'],
                'document' => ['root' => 'card', 'ids' => ['card', 'title'], 'text' => 'Welcome visitor', 'roundtrip' => ['id' => 'card', 'type' => 'Box', 'children' => [['id' => 'title', 'type' => 'Text', 'children' => ['Welcome']], ' visitor']]],
                'presence' => ['alpha' => true, 'beta' => false, 'color' => '#123456'],
                'selected' => ['id' => 'beta', 'callbacks' => ['beta']],
                'closed_screen' => ['ids' => ['alpha', 'document'], 'stores' => ['alpha.user'], 'callbacks' => ['beta']],
                'remounted' => ['ids' => ['alpha', 'beta', 'document'], 'name' => 'Bob'],
                'ssr' => ['text' => 'Server screen', 'screen_count' => 1, 'errors' => []],
                'screen_schema' => ['text' => 'Welcome visitor', 'prop' => 'kept', 'title' => 'schema hint'],
                'released_store' => ['ids' => ['alpha', 'beta', 'document'], 'keys' => ['alpha.user'], 'beta_values' => []],
                'hook_value' => 'Grace',
                'presence_cleared' => ['alpha' => false, 'beta' => false, 'color' => ''],
                'uncontrolled' => ['active' => 'beta'],
                'close_activation' => ['before' => ['beta', 'alpha'], 'after' => ['beta', 'alpha'], 'selected' => 'alpha'],
                'main_commonjs' => ['text' => 'Server screen', 'screen_count' => 1, 'errors' => []],
                'fancy_adapter_esm' => ['text' => 'Adapter content', 'active' => true, 'errors' => []],
                'fancy_adapter_commonjs' => ['text' => 'Adapter content', 'active' => true, 'errors' => []],
                'thumbnails' => ['ids' => ['alpha', 'beta', 'document'], 'titles' => ['Renamed', 'Beta', 'Document'], 'frames' => 3, 'active' => 'beta'],
                'shared_store' => [
                    ['first' => true, 'second' => false, 'registered' => true, 'value' => 'Bob', 'hook_value' => 'Bob'],
                    ['first' => false, 'second' => true, 'registered' => true, 'value' => 'Bob', 'hook_value' => 'Bob'],
                ],
                'stability' => ['settled' => true, 'before' => 10, 'after' => 10, 'observed_ms' => 750],
            ],
        ];
    }

    public function test_the_independent_corpus_has_twenty_six_required_checks(): void
    {
        $this->assertTrue(class_exists(ScreensChecks::class), 'The screens checker is missing.');
        $out = ScreensChecks::evaluate(self::observed());
        $this->assertCount(26, $out['steps']);
        $this->assertSame([], $out['failures']);
    }

    public static function broken(): array
    {
        return [
            'no executed candidate' => ['coverage', ['packages' => []], 'candidate-loaded'],
            'incomplete registry' => ['registry', [], 'registry'],
            'store crossed screens' => ['stores', ['alpha.user' => ['name' => 'Bob']], 'scoped-stores'],
            'mount store omitted by public hook' => ['mount_store', [], 'mount-store'],
            'mutation did not reach UI' => ['mutated', ['alpha' => 'Grace', 'beta' => 'Bob', 'input' => 'Ada'], 'store-mutation'],
            'rename lost state' => ['renamed', ['id' => 'alpha', 'title' => 'Renamed', 'name' => 'Ada'], 'metadata-update'],
            'schema became markup' => ['schema', ['text' => '', 'elements' => 1, 'unknown' => ''], 'schema'],
            'synthetic handles exported' => ['document', ['root' => 'card', 'ids' => ['card', 'title', 'synthetic'], 'text' => 'Welcome visitor', 'roundtrip' => []], 'document'],
            'presence crossed screens' => ['presence', ['alpha' => true, 'beta' => true, 'color' => '#123456'], 'presence'],
            'selection callback absent' => ['selected', ['id' => 'beta', 'callbacks' => []], 'switcher-select'],
            'stale store after close' => ['closed_screen', ['ids' => ['alpha', 'document'], 'stores' => ['alpha.user', 'beta.user'], 'callbacks' => ['beta']], 'lifecycle-close'],
            'remount lost external store' => ['remounted', ['ids' => ['alpha', 'beta', 'document'], 'name' => ''], 'lifecycle-remount'],
            'SSR failure' => ['ssr', ['text' => '', 'screen_count' => 0, 'errors' => ['window is not defined']], 'ssr'],
            'idle render loop' => ['stability', ['settled' => false], 'settles'],
        ];
    }

    #[DataProvider('broken')]
    public function test_each_broken_contract_is_red(string $key, array $value, string $expected): void
    {
        $this->assertTrue(class_exists(ScreensChecks::class), 'The screens checker is missing.');
        $driver = self::observed();
        if ($key === 'coverage') {
            $driver[$key] = $value;
        } else {
            $driver['observations'][$key] = $value;
        }
        $this->assertContains($expected, array_column(ScreensChecks::evaluate($driver)['failures'], 'check'));
    }

    public function test_missing_diagnostics_and_driver_errors_never_count_as_a_pass(): void
    {
        $this->assertTrue(class_exists(ScreensChecks::class), 'The screens checker is missing.');
        foreach (['page_errors', 'console_errors', 'errors', 'closed'] as $key) {
            $driver = self::observed();
            unset($driver[$key]);
            $this->assertContains('no-errors', array_column(ScreensChecks::evaluate($driver)['failures'], 'check'), $key);
        }
        $driver = self::observed();
        $driver['errors'][] = 'native driver exited 1';
        $this->assertContains('no-errors', array_column(ScreensChecks::evaluate($driver)['failures'], 'check'));
    }

    public function test_the_retained_real_071_capture_exposes_the_idle_loop_without_hiding_its_passing_interactions(): void
    {
        $control = json_decode((string) file_get_contents(base_path('tests/Fixtures/screens/screens-071-idle-loop.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('650dab5ab3270edefbcad05957b3819686a1d6d5', $control['commit']);
        $this->assertSame(0, $control['paid_calls']);
        // The original capture predates the mount-time hook and review additions.
        // Its missing new evidence must refuse, never be filled in afterward.
        $this->assertSame(['mount-store', 'screen-schema', 'store-release', 'live-store-values', 'presence-clear',
            'uncontrolled-switcher', 'close-without-activation', 'main-commonjs', 'fancy-adapter-esm', 'fancy-adapter-commonjs', 'switcher-thumbnails', 'shared-store-lifetime', 'settles'],
            array_column(ScreensChecks::evaluate($control['driver'])['failures'], 'check'));
        $this->assertSame(['settled' => false, 'before' => 233, 'after' => 2221, 'frames' => 30], $control['driver']['observations']['stability']);
        $this->assertTrue($control['driver']['closed']);
    }
}
