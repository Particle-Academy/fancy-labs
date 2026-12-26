<?php

declare(strict_types=1);

namespace App\Lab\Screens;

/** Independent expectations for the fixed, zero-paid consumer corpus. */
final class ScreensChecks
{
    public const STEPS = ['candidate-loaded', 'registry', 'mount-store', 'scoped-stores', 'store-mutation', 'metadata-update', 'schema', 'document', 'presence', 'switcher-select', 'lifecycle-close', 'lifecycle-remount', 'ssr', 'screen-schema', 'store-release', 'live-store-values', 'presence-clear', 'uncontrolled-switcher', 'close-without-activation', 'main-commonjs', 'fancy-adapter-esm', 'fancy-adapter-commonjs', 'switcher-thumbnails', 'shared-store-lifetime', 'settles', 'no-errors'];

    public static function evaluate(array $driver): array
    {
        $o = is_array($driver['observations'] ?? null) ? $driver['observations'] : [];
        $steps = [];
        $failures = [];
        $add = static function (string $check, bool $pass, string $expected) use (&$steps, &$failures): void {
            $steps[] = ['index' => count($steps), 'call' => $check, 'by' => 'lab', 'check' => $check, 'pass' => $pass, 'problems' => $pass ? [] : [$expected]];
            if (! $pass) {
                $failures[] = ['check' => $check, 'step' => null, 'detail' => $expected];
            }
        };
        $add('candidate-loaded', is_string($driver['version'] ?? null) && $driver['version'] !== ''
            && is_array($driver['coverage']['packages'] ?? null)
            && in_array('@particle-academy/fancy-screens', $driver['coverage']['packages'], true), 'A fancy-screens function must execute, at the verified installed version.');
        $add('registry', self::same($o['registry'] ?? null, [
            ['id' => 'alpha', 'title' => 'Alpha', 'lifecycle' => 'active'],
            ['id' => 'beta', 'title' => 'Beta', 'lifecycle' => 'active'],
            ['id' => 'document', 'title' => 'Document', 'lifecycle' => 'active'],
        ]), 'Exactly alpha, beta and document register with their titles and active lifecycle.');
        $add('mount-store', self::same($o['mount_store'] ?? null, ['user' => ['name' => 'Ada']]), 'A child store registered at initial mount must appear in the public useScreens storeValues snapshot.');
        $add('scoped-stores', self::same($o['stores'] ?? null, ['alpha.user' => ['name' => 'Ada'], 'beta.user' => ['name' => 'Bob']]), 'Same-named stores stay scoped to their own screens and expose their actual values.');
        $add('store-mutation', self::same($o['mutated'] ?? null, ['alpha' => 'Grace', 'beta' => 'Bob', 'input' => 'Grace']), 'A public registry store mutation updates alpha and its input, leaving beta unchanged.');
        $add('metadata-update', self::same($o['renamed'] ?? null, ['id' => 'alpha', 'title' => 'Renamed', 'name' => 'Grace']), 'A title update preserves the screen identity and store value.');
        $schema = $o['schema'] ?? [];
        $add('schema', ($schema['text'] ?? null) === '<img src=x onerror=alert(1)>' && ($schema['elements'] ?? null) === 0
            && is_string($schema['unknown'] ?? null) && str_contains($schema['unknown'], 'Unknown schema component: NotRegistered'), 'Registered schema components render literal text; an unregistered name remains an observable error placeholder.');
        $add('document', self::same($o['document'] ?? null, ['root' => 'card', 'ids' => ['card', 'title'], 'text' => 'Welcome visitor',
            'roundtrip' => ['id' => 'card', 'type' => 'Box', 'children' => [['id' => 'title', 'type' => 'Text', 'children' => ['Welcome']], ' visitor']]]), 'DocTree roundtrips text and input order, renders through Screen.doc, and exposes authored handles only.');
        $add('presence', self::same($o['presence'] ?? null, ['alpha' => true, 'beta' => false, 'color' => '#123456']), 'Presence class and color apply only to the targeted alpha screen.');
        $add('switcher-select', self::same($o['selected'] ?? null, ['id' => 'beta', 'callbacks' => ['beta']]), 'A real switcher activation selects beta and invokes its controlled callback exactly once.');
        $add('lifecycle-close', self::same($o['closed_screen'] ?? null, ['ids' => ['alpha', 'document'], 'stores' => ['alpha.user'], 'callbacks' => ['beta']]), 'Closing beta unregisters its screen and store, invoking close exactly once.');
        $add('lifecycle-remount', self::same($o['remounted'] ?? null, ['ids' => ['alpha', 'beta', 'document'], 'name' => 'Bob']), 'Remounting beta restores its external store and one registry entry.');
        $add('ssr', self::same($o['ssr'] ?? null, ['text' => 'Server screen', 'screen_count' => 1, 'errors' => []]), 'The same package renders a Screen on the server without browser globals.');
        $add('screen-schema', self::same($o['screen_schema'] ?? null, ['text' => 'Welcome visitor', 'prop' => 'kept', 'title' => 'schema hint']), 'Screen.schema must render the registered component and preserve its authored props.');
        $add('store-release', self::same($o['released_store'] ?? null, ['ids' => ['alpha', 'beta', 'document'], 'keys' => ['alpha.user'], 'beta_values' => []]), 'Unmounting the store child must release beta.user while its Screen remains registered.');
        $add('live-store-values', ($o['hook_value'] ?? null) === 'Grace', 'The next public useScreens snapshot, after the metadata render, must contain the changed registered store value.');
        $add('presence-clear', self::same($o['presence_cleared'] ?? null, ['alpha' => false, 'beta' => false, 'color' => '']), 'Clearing presence must remove the focused class and agent color.');
        $add('uncontrolled-switcher', self::same($o['uncontrolled'] ?? null, ['active' => 'beta']), 'An uncontrolled switcher must select beta through its own state.');
        $add('close-without-activation', self::same($o['close_activation'] ?? null, ['before' => ['beta', 'alpha'], 'after' => ['beta', 'alpha'], 'selected' => 'alpha']), 'Closing inactive beta must not activate it or invoke selection.');
        $add('main-commonjs', self::same($o['main_commonjs'] ?? null, ['text' => 'Server screen', 'screen_count' => 1, 'errors' => []]), 'The CommonJS main entry must render the same Screen on the server.');
        foreach (['fancy_adapter_esm' => 'fancy-adapter-esm', 'fancy_adapter_commonjs' => 'fancy-adapter-commonjs'] as $field => $check) {
            $add($check, self::same($o[$field] ?? null, ['text' => 'Adapter content', 'active' => true, 'errors' => []]), 'The opt-in react-fancy adapter must render its child and active prop in '.$check.'.');
        }
        $add('switcher-thumbnails', self::same($o['thumbnails'] ?? null, ['ids' => ['alpha', 'beta', 'document'],
            'titles' => ['Renamed', 'Beta', 'Document'], 'frames' => 3, 'active' => 'beta']), 'The thumbnail grid, without a tab header, must render all three titled frames and activate beta when clicked.');
        $add('shared-store-lifetime', self::same($o['shared_store'] ?? null, [
            ['first' => true, 'second' => false, 'registered' => true, 'value' => 'Bob', 'hook_value' => 'Bob'],
            ['first' => false, 'second' => true, 'registered' => true, 'value' => 'Bob', 'hook_value' => 'Bob'],
        ]), 'Either same-name registration may unmount while the remaining owner keeps beta.user and its public hook value.');
        $stability = $o['stability'] ?? [];
        $elapsed = $stability['observed_ms'] ?? null;
        $add('settles', ($stability['settled'] ?? null) === true && is_int($stability['before'] ?? null)
            && $stability['before'] === ($stability['after'] ?? null) && (is_int($elapsed) || is_float($elapsed))
            && $elapsed >= (int) config('lab.screens.quiet_window_ms', 750), 'After initial settling, the render count must remain unchanged for the entire configured quiet window, not only a short gap between periodic renders.');
        $add('no-errors', ($driver['page_errors'] ?? null) === [] && ($driver['console_errors'] ?? null) === []
            && ($driver['errors'] ?? null) === [] && ($driver['closed'] ?? null) === true, 'Driver, browser and console diagnostics must be present and empty, with browser and loopback server closed.');

        return ['steps' => $steps, 'failures' => $failures];
    }

    private static function same(mixed $actual, mixed $expected): bool
    {
        $normalize = static function (mixed $value) use (&$normalize): mixed {
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    ksort($value);
                }

                return array_map($normalize, $value);
            }

            return $value;
        };

        return $normalize($actual) === $normalize($expected);
    }
}
