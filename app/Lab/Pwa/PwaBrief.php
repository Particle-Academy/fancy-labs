<?php

declare(strict_types=1);

namespace App\Lab\Pwa;

final class PwaBrief
{
    public static function get(): array
    {
        return ['slug' => PwaRunner::REFERENCE, 'title' => 'PWA lifecycle: first control, proposed updates and offline app shell',
            'brief' => 'Install the selected packed fancy-pwa candidate into an isolated React consumer. Build two production versions with its own Vite plugin and service-worker toolkit. In a fresh headless browser context, type an unsaved draft before releasing the first worker script; after control there must be no navigation and the draft must remain. A second worker waits and reports an update without reloading. Explicit acceptance reloads exactly once and shows the new build. In a separate fresh two-tab context, accepting in one reloads both tabs exactly once. The installed app opens offline. Use only loopback HTTP, retain navigation counts, actual input, controlling/waiting state and build labels. Missing evidence, changed installed or built bytes, unexpected console errors, external requests and non-zero exits fail. No model is called.',
            'structural' => 'Independent checks of raw first-control, waiting-update, acceptance, two-tab and offline observations. The packed candidate, installed module bytes, both production outputs and original driver receipts must agree before exact commit credit.',
            'semantic' => ''];
    }
}
