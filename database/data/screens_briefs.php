<?php

declare(strict_types=1);

return [[
    'slug' => 'screens-consumer-v1',
    'title' => 'Screens: addressable surfaces, scoped stores and navigation',
    'brief' => 'A consumer installs the selected fancy-screens packed commit in an isolated React app that cannot resolve ancestor packages. A real browser registers Alpha, Beta and a document screen, observes initial and changing useScreens().storeValues, attaches and unmounts a child store, renders Screen.schema with props and a DocTree, applies and clears presence, operates controlled and uncontrolled switchers and a headerless thumbnail grid, closes without activating, remounts a screen, and observes an entire quiet interval. Two same-name store registrations preserve the remaining owner when either leaves. The main ESM and CommonJS exports render on the server. A separate isolated installation explicitly opts into react-fancy and renders both adapter exports. A scripted zero-paid reference; no model.',
    'structural' => <<<'TXT'
The twenty-six checks are independent of the candidate's answers:
- Native browser function coverage must measure fancy-screens. The selected commit, packed bytes, version, both npm ledgers and the retained source proof must agree before any package credit.
- The registry contains exactly alpha/Alpha, beta/Beta and document/Document, each active.
- A child calls useRegisterStore at initial mount, before its parent Screen effect. The alpha entry returned by useScreens().storeValues contains user.name = Ada; a raw registry value alone is not evidence for this check.
- alpha.user contains Ada and beta.user contains Bob; same-named stores remain scoped.
- Mutating alpha.user through the public registry changes its value and visible input to Grace; beta remains Bob.
- Renaming Alpha to Renamed preserves its identity and Grace state.
- A registered schema component renders the literal text <img src=x onerror=alert(1)> without an image element. An unregistered NotRegistered name renders the documented visible error placeholder.
- DocTree roundtrips authored card/title handles, Welcome plus the ordered literal suffix, renders Welcome visitor through Screen.doc, and excludes synthetic handles from addressableIds.
- Presence applies the focused class and #123456 color to alpha only.
- A real switcher click selects beta and invokes its controlled callback exactly once.
- Closing beta removes its registry entry and beta.user store, with exactly one close callback.
- Remounting beta registers one entry and reuses the external Bob store.
- Server rendering returns exactly one Screen containing Server screen, without browser-global errors.
- Screen.schema renders Welcome visitor and forwards data-schema-prop=kept and title=schema hint to the registered component.
- Unmounting the store child releases beta.user while beta remains a registered Screen; useScreens reports no remaining beta store value.
- After alpha.user changes and the already-required metadata action renders the consumer again, its next public useScreens().storeValues snapshot contains Grace. An earlier snapshot is not required to subscribe to store changes.
- Clearing presence removes alpha's focus class and agent color.
- An uncontrolled switcher selects beta through its own state.
- After controlled selection returns to alpha, closing inactive beta adds no selection callback and leaves alpha selected.
- The main CommonJS entry renders the same single Server screen.
- A separate consumer explicitly installs the candidate's optional react-fancy peer; the ESM adapter forwards its child and active prop.
- That separate consumer's CommonJS adapter forwards the same child and active prop.
- A thumbnail-mode switcher with its tab header disabled renders exactly three titled frames (Renamed, Beta and Document); clicking the beta thumbnail selects beta through the grid's own state.
- Two child components register the same beta.user store. Either component may unmount while the remaining registration preserves Bob in both the registry and the next public hook snapshot. The final unmount still releases the store as required above.
- With no action pending, initial registration settles within thirty observed frames with three stable frames, then the render count remains unchanged for an entire quiet interval. The default interval is750ms, configured by FLABS_SCREENS_QUIET_WINDOW_MS; a short gap between100ms periodic renders is insufficient. These are configurable lab limits, not model budgets.
- Driver, page and console diagnostics are present and empty. The browser and temporary loopback listener close. A nonzero native driver exit cannot pass.
TXT,
    'semantic' => 'Scripted public-API and browser observations only. No model or semantic judge is used; cost is zero.',
]];
