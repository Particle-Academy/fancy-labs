<?php

declare(strict_types=1);

namespace App\Lab\Devtools;

final class DevtoolsBrief
{
    public static function get(): array
    {
        return ['slug' => DevtoolsRunner::REFERENCE, 'title' => 'Devtools panel: real consumer diagnostics in light and dark hosts',
            'brief' => 'Install the selected packed fancy-devtools candidate in a small isolated React consumer. Open its real panel in one headless browser, in both light and dark host themes. The panel is intentionally dark: check the documented root dark-role kit tokens, explicit --fdt overrides and original fallbacks. Check structured problems and acknowledgement, Human+ activity, adapter failure isolation, query normalization, bounded timeline and unregister, identical redacted agent exports and clear, browser diagnostics and their teardown, and a real React render error with its host fallback. Importing alone never mounts a panel. Unexpected console errors, external requests, missing observations and wrong candidate bytes fail. No model is called.',
            'structural' => 'Independent checks of raw DOM, computed styles and shared-store/agent snapshots in both host themes. Packed integrity, installed bytes and original finite receipts must agree before candidate credit. Native non-zero exits always fail.',
            'semantic' => ''];
    }
}
