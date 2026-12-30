<?php

declare(strict_types=1);

namespace App\Lab\NativeUi;

final class NativeBrief
{
    public static function get(): array
    {
        return ['slug' => NativeRunner::REFERENCE, 'title' => 'Native UI: packed Expo consumer, component behaviour and exact device workflow',
            'brief' => 'Install the selected react-native-fancy commit as a packed artifact into a fresh Expo consumer. Type-check its public API and produce Android and iOS JavaScript bundles with the selected ESM bytes. Run native component tests in light and dark modes: Button press and disabled state, controlled Input and Textarea changes, List selection, Sheet close by button, backdrop and swipe, theme colours, accessible names, roles and states. Require the exact selected commit to have successful android and ios jobs in its Device tests workflow; keep the run URL and results. Missing, unfinished, failed or cancelled device evidence fails; unreachable GitHub is unknown. This test does not cover a real phone, TalkBack or VoiceOver. No model, account, cloud build or local emulator is used.',
            'structural' => 'All 18 named native cases execute without skips, both Expo platform bundles contain the selected bytes, the original command exits are zero, and both exact-commit device jobs succeed. Verify the packed artifact and all installed files before execution and again before credit.',
            'semantic' => ''];
    }
}
