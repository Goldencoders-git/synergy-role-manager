# Known Issues & Deferred Improvements
**Project:** Synergy Role Manager  
**Version at registration:** 1.1.13  
**Origin:** Phase 4 — Final QA, Permission Matrix & Release Readiness  
**Status:** Open — Documented / Deferred  
**Classification:** Non-blocking Known Issues & Technical Debt

## 1. Purpose and Policy

This document records known limitations, minor inconsistencies, deferred improvements, and verification gaps identified during the Phase 4 review.

These items are acknowledged and intentionally deferred. They are not considered release blockers for the current version and do not require immediate corrective work.

The project should continue progressing toward stable releases rather than repeatedly reopening completed phases to address every minor issue or theoretical edge case.

Each item should be reconsidered when a future update touches the relevant functionality, documentation, build process, or infrastructure.

No item in this document independently authorizes a code change, architectural modification, or expansion of an approved development scope.

## 2. Known Issues and Deferred Improvements

### KI-01 — AUD-24: Interactive Role Deletion and Generation Verification
**Priority:** Medium  
**Area:** Role ownership and deletion integrity  
**Status:** Deferred

The current interactive `delete_role()` path verifies role ownership through the ownership lease but does not compare the role's current generation token with its recorded generation.

If an externally managed actor deletes an ARM-owned role and later recreates another role with the exact same key, the existing lease may still permit ARM to delete the replacement role.

A minimal backward-compatible correction has been identified: compare generation tokens when a recorded token exists, and return HTTP 409 on mismatch. Roles created before the generation-token mechanism, which have no recorded token, should retain their existing behavior.

**Future action:** Revisit this check when the role deletion and ownership lifecycle code is next modified.

### KI-02 — AUD-24: Role Creation Generation-Stamping Window
**Priority:** Low  
**Area:** Role creation and generation integrity  
**Status:** Documented limitation

There is a narrow execution window between `add_role()` and `establish_generation()`.

If an external actor removes and identically recreates the role during this interval, the subsequent generation-stamping operation may stamp the externally recreated entry.

WordPress role storage does not provide an independent generation counter capable of distinguishing two identical role entries in this situation.

**Future action:** Retain this limitation in the technical risk documentation. Reassess only if WordPress introduces a suitable generation mechanism or the underlying role lifecycle architecture changes.

### KI-03 — Changelog Description of Duplicate Identity Handling
**Priority:** Low  
**Area:** Documentation / `readme.txt`  
**Status:** Documentation inconsistency

The current changelog wording suggests that duplicate identities are merged or unified.

The approved and implemented behavior is different: if historical duplicate identities are detected, the entire migration stops before making any changes. Duplicate records are never merged, deleted, or resolved by selecting a winner.

**Future action:** Correct the changelog wording during a future documentation maintenance update.

The intended description is:

"Duplicate identities stop the entire migration before any changes are made. They are never merged or deleted (Stop-All)."

### KI-04 — Outdated Test Counts in the Changelog
**Priority:** Low  
**Area:** Documentation / `readme.txt`  
**Status:** Documentation inconsistency

The test count displayed in the changelog does not reflect the latest verified suite.

At the time of the Phase 4 review, the full PHPUnit suite contained 507 tests and 2,841 assertions.

**Future action:** Update the published test figures when the changelog or release notes are next revised. Always use the actual results of the relevant release candidate rather than treating historical counts as permanent values.

### KI-05 — WordPress.org Metadata Consistency
**Priority:** Low  
**Area:** Plugin metadata and presentation  
**Status:** Deferred

Some public-facing metadata is not fully aligned with the plugin's current identity:

- The `readme.txt` title still uses `Advanced Role Manager`.
- The plugin header identifies the product as `Synergy Role Manager`.
- The contributors field still contains a placeholder value.

These inconsistencies do not affect plugin functionality.

**Future action:** Review and align the public-facing metadata before or during a future WordPress.org publication or metadata maintenance task.

### KI-06 — Translation Template Maintenance
**Priority:** Low  
**Area:** Localization / `languages/advanced-role-manager.pot`  
**Status:** Deferred

The existing POT file contains outdated metadata and source references:

- Its creation date is outdated.
- Some source references point to the old `includes/` structure instead of the current `src/` structure.
- Its project identifier still uses the former product name.

Only the POT template is currently included; no PO or MO translation files are shipped.

**Future action:** Regenerate and review the POT file when localization or translation support is next maintained.

### KI-07 — External Font Dependency
**Priority:** Low  
**Area:** Frontend assets / CSS  
**Status:** Documented

The generated CSS imports the Vazirmatn font from `cdn.jsdelivr.net`.

This introduces an external runtime dependency and may affect offline availability, privacy considerations, and environments that restrict external requests.

**Future action:** Reconsider whether the font should remain externally hosted or be bundled locally when frontend assets or typography are next revised.

No immediate change is required.

### KI-08 — Historical Audit Report Reference
**Priority:** Low  
**Area:** Internal QA documentation  
**Status:** Documentation inconsistency

The AUD-17 evidence references in `FINAL-REMEDIATION-REPORT-1.1.13.md` do not point to the most directly relevant test coverage.

The actual role-count aggregation coverage is provided by `RoleCountAggregationTest`.

**Future action:** Correct the historical evidence reference when the remediation report is next consolidated or updated. This does not invalidate the verified test results.

### KI-09 — Build Output and Git Ignore Alignment
**Priority:** Low  
**Area:** Build configuration / repository hygiene  
**Status:** Deferred

The `.gitignore` configuration ignores `/assets/dist/`, while the actual build output directory is `dist/`.

The repository also contains tracked development source-map files in the build output. The Phase 4 production Release Candidate was independently built without source maps, so those files were not included in that package.

**Future action:** Review the ignore rules, tracked build artifacts, and development-versus-production asset policy during a future build-system maintenance task.

Do not remove or untrack existing files without a separately reviewed change.

### KI-10 — Full WordPress Lifecycle Smoke Test
**Priority:** Low  
**Area:** Integration verification  
**Status:** Not yet performed

The Phase 4 review verified installation, upgrade, migration, and uninstall behavior through PHPUnit contracts and previous real-engine database tests.

However, a complete install → upgrade → uninstall smoke test on a disposable, fully running WordPress instance was not performed.

**Future action:** Run this test when a suitable disposable WordPress environment is available.

This verification gap should not be represented as a failed test; it remains unverified.

### KI-11 — Cypress Component and E2E Verification
**Priority:** Low  
**Area:** Frontend testing  
**Status:** Resolved — both layers executed and green (see the 1.1.14 QA update below)

Cypress component and E2E tests were not executed during Phase 4 because the required Cypress binary was unavailable and the E2E configuration requires a running WordPress test site.

The previous Cypress installation attempt failed its checksum/size validation.

**Future action:** Execute the existing Cypress test layers when the required environment is available and installation prerequisites can be satisfied under the project's tooling and authorization rules.

Do not substitute unapproved browser frameworks or independently install browser infrastructure.

**Resolved (1.1.14 QA, 2026-11-17):** the Cypress binary in `E:/HermesData/tools/CypressCache` verifies and both layers now run with the machine's installed Chrome (`--browser chrome`), without installing any browser or test infrastructure.

| Command | Result |
|---|---|
| `npx cypress run --component --browser chrome` | **65 / 65 passing**, 10 specs, exit 0 (guide spec: 12 / 12) |
| `npm run test:e2e` (`node cypress/run-e2e-with-proxy-bypass.js --browser chrome`) | **49 / 49 passing**, 8 specs, exit 0 (guide spec: 9 / 9) |

Both suites run against the real WordPress admin at `http://projects.test`. `cypress verify`'s Electron smoke test still hangs in this environment, which is why runs select Chrome explicitly.

The remaining localisation limit is recorded as KI-15.

### KI-12 — Database Concurrency Evidence Scope
**Priority:** Low  
**Area:** Database reliability / concurrency testing  
**Status:** Documented limitation

The existing MySQL and MariaDB concurrency evidence was obtained using separate processes on the same host.

The evidence includes 36/36 concurrency checks per engine and additional corrective checks, but it was not barrier-synchronized and does not establish a multi-host locking guarantee.

**Future action:** Extend concurrency verification if a dedicated multi-host or appropriately synchronized database test environment becomes available, particularly when relevant database or settlement behavior is changed.

### KI-13 — Role Count Query Plan Evidence
**Priority:** Low  
**Area:** Performance verification  
**Status:** Documented limitation

The role-count implementation uses the WordPress `count_users()` aggregate and avoids the previous per-role query pattern in normal operation.

The Phase 4 review did not produce a separate EXPLAIN capture for the underlying `count_users()` query.

**Future action:** Revisit only if role-count performance becomes a demonstrated concern or the aggregation implementation changes.

### KI-14 — User Guide Screenshots Pending
**Priority:** Low  
**Area:** Documentation / admin UI content  
**Status:** Resolved (1.1.14 QA, 2026-11-17)

The 1.1.14 User Guide page originally shipped twelve labelled screenshot
placeholders. All twelve images now exist in `assets/guide/` and are part of
the production bundle (`dist/`, 12 emitted PNGs).

Verified: `npm run build` exit 0 with all twelve assets emitted; the component
spec asserts every figure decodes (`complete`, `naturalWidth > 0`) and the E2E
spec asserts the same for the image actually served by WordPress, plus alt
text and captions. `assets/guide/README.md` documents the shipped set.

The placeholder component remains in `GuideScreenshot` as the fallback for a
future screenshot that has not been produced yet; dropping a file into
`assets/guide/` still replaces it with no code change.

### KI-15 — Language Switch Sits Below the Fold in the Permanent Drawer
**Priority:** Low  
**Area:** Admin layout (`assets/src/components/layout/AppLayout.js`)  
**Status:** Resolved (responsive admin shell correction, 2026-11-18)

Original symptom: the permanent drawer was anchored below the sticky app bar
but sized `calc(100vh - <admin bar height>)`, so at 1440×900 its footer — which
held the Persian/English switch — started about 9 px below the window and was
clipped until the page was scrolled.

Root cause: the drawer's paper was a sticky element inside a flex row whose
height came from the app bar above it, while its height was derived from the
viewport. Sticky top offset and static position therefore disagreed, and its
sticky range depended on the page being long enough to scroll.

Resolution (see section 3): the language switch moved to the top bar, opposite
the page title, and the sider is now viewport-pinned and sized from the measured
admin-bar height. The switch is on screen at every supported viewport without
scrolling, in both RTL and LTR.

Superseded (2026-11-19, see section 4): the owner decided the plugin needs no
language switch at all, so the control was removed rather than repositioned.
WordPress' admin language is now the single source of truth for the panel's
language and direction; the drawer therefore has no below-the-fold control to
place.

### KI-16 — Admin Shell Geometry Hard-Coded Against WordPress Chrome
**Priority:** Medium  
**Area:** Admin layout (`assets/src/components/layout/AppLayout.js`,
`assets/src/components/layout/wpAdminChrome.js`, `assets/src/styles/global.scss`)  
**Status:** Resolved (responsive admin shell correction, 2026-11-18)

Symptoms: the sider painted over the top bar while scrolling; a horizontal gap
remained at mobile viewport edges (and the opposite edge was pulled off screen
in LTR); a ~46 px dead band stayed under the top edge after WordPress's admin
bar had scrolled away on small screens; and the sider jumped at the end of a
page.

Root causes, each confirmed by live measurement:

1. The sider's paper (`z-index: 1200`) and the app bar (`z-index: 1100`) were
   two positioned siblings that overlapped; the higher one won.
2. The app bar spanned the whole row, above the sider, instead of occupying the
   content column beside it.
3. The admin-bar offset came from `--wp-admin--admin-bar--height`, which stays
   set after WordPress switches the bar to `position: absolute` and it scrolls
   out of view.
4. The content pull-in cancelled a single logical side with a hard-coded 20 px,
   so it landed off-screen in one direction and left 10 px unused at mobile
   widths (where the inset is 10 px).
5. The sider was sticky inside a containing block that ends above the document
   bottom (WordPress' footer and `#wpbody-content` bottom padding sit below the
   plugin shell), so it was dragged up at the end of every page.

Resolution: the shell is one flex row — a viewport-pinned sider column plus a
content column holding the sticky app bar and the page. The app bar sits on
MUI's app-bar layer (above the sider, below the modal drawer), the responsive
insets and the admin-bar offset are measured from the live DOM and published as
CSS custom properties, and the sider is `position: fixed` under the measured
admin bar. Measured behaviour is recorded in the Cypress specs
`cypress/component/AppLayout.cy.js` and `cypress/e2e/layout/admin-shell.cy.js`.

## 3. Correction Record — Responsive Admin Shell (2026-11-18)

Owner-approved correction of the shared admin shell, driven by the read-only
layout audit. It resolves KI-15 and KI-16 and changes no other behaviour.

### 3.1 Root causes confirmed by implementation

| # | Symptom | Confirmed cause |
|---|---|---|
| 1 | Sider covered the top bar while scrolling | Sider paper (`z-index: 1200`) and app bar (`z-index: 1100`) were overlapping positioned siblings; the higher layer won. |
| 2 | Top bar spanned the whole row | App bar was rendered above the sider in the shell, not inside the content column beside it. |
| 3 | Empty band under the top edge on small screens | `--wp-admin--admin-bar--height` stays set after WordPress switches `#wpadminbar` to `position: absolute` and it scrolls out of view, so the sticky offset remained 46 px. |
| 4 | Gap at mobile edges / off-screen edge in LTR | The pull-in cancelled one *logical* side with a hard-coded 20 px while the admin content inset is direction-aware, 20 px on desktop and 10 px on small screens, and follows WordPress' locale rather than the panel language. |
| 5 | Sider jumped (~32 px) at the end of a page | Sider was `position: sticky` inside a containing block that ends above the document bottom (WordPress' footer and `#wpbody-content` bottom padding sit below the shell), so its bottom edge was pulled up at maximum scroll. |
| 6 | Sider scrolled out of view instead of pinning (found while fixing #5) | With `align-items: flex-start` the sider column no longer stretched, so the sticky paper had zero travel range. |
| 7 | Language switch ~9 px below the fold at 1440×900 (KI-15) | The switch sat in the drawer footer, which was laid out from the app-bar-relative flow position but sized from the viewport. |
| 8 | Open mobile drawer sat under the top bar (found by the new test) | Raising the app bar to `drawer + 1` put it above MUI's modal drawer layer; the bar must stay on its own layer, above the *permanent* sider only. |

### 3.2 Corrections implemented

- **Shell structure** (`AppLayout.js`): one flex row — a sider column plus a
  content column that owns the sticky app bar and the `<main>` content. The app
  bar therefore occupies the area beside the sider.
- **Stacking**: permanent sider paper at `zIndex.appBar - 1`, app bar on MUI's
  app-bar layer, modal drawer and backdrop above both.
- **Sider placement**: `position: fixed`, top = measured admin-bar height,
  height = `100vh - <measured>`, inline start = measured shell edge, with
  `overflow-y: auto` so a long navigation list never pushes anything off screen.
- **Admin-bar integration** (`wpAdminChrome.js`, new): measures the live admin
  bar (fixed, absolute-and-scrolled, hidden, absent) and the admin content
  padding, and publishes `--arm-adminbar-offset`, `--arm-wp-inset-left/right`
  and `--arm-drawer-inset` on `#arm-root`. Re-measures on mount, resize, scroll,
  load, size changes and panel direction changes.
- **Responsive spacing** (`global.scss`): the pull-in cancels the *measured*
  physical left/right padding on both sides, so the shell matches the admin
  content box at every breakpoint and in both directions; the mobile
  margin reset is gone.
- **Header language control**: the existing Persian/English switch (same
  component, same `data-testid`s, same persistence) moved from the drawer
  footer to the top bar, opposite the page title, with a dark-bar treatment and
  compact padding on small screens. The drawer footer is gone.
- **User Guide offsets**: the guide's sticky contents panel and scroll margins
  now consume the same measured admin-bar variable instead of the WordPress
  one, so they stay aligned with the shell. Guide content and screenshots are
  untouched.

### 3.3 Files changed

| File | Why |
|---|---|
| `assets/src/components/layout/AppLayout.js` | Shell structure, stacking, sider placement, header language switch. |
| `assets/src/components/layout/wpAdminChrome.js` | New: live measurement of admin bar, content insets and sider inset. |
| `assets/src/styles/global.scss` | Measured, physical content pull-in replacing the hard-coded one. |
| `assets/src/pages/UserGuidePage.js` | Sticky offsets consume the measured admin-bar variable. |
| `cypress/component/AppLayout.cy.js` | New: shell geometry, stacking, header switch, measurement units. |
| `cypress/e2e/layout/admin-shell.cy.js` | New: real-admin geometry matrix (viewport × direction × scroll position). |
| `docs/KNOWN-ISSUES.md` | This record; KI-15 resolved, KI-16 added and resolved. |

### 3.4 Verification

Commands (all from the plugin root):

| Command | Result |
|---|---|
| `npm run build` | exit 0; `webpack 5.107.2 compiled with 3 warnings` — the three pre-existing bundle-size warnings (app.js 1.18 MiB, `0cfcc94074553e293125.png` 416 KiB, entrypoint size); no new warnings. |
| `npx cypress run --component` | 11 specs, 77/77 passing. |
| `node cypress/run-e2e-with-proxy-bypass.js --spec cypress/e2e/layout/admin-shell.cy.js` | 12/12 passing. |
| `node cypress/run-e2e-with-proxy-bypass.js` (full suite) | 9 specs, 61/61 passing (attribution 6, dashboard 4, audit 5, guide 9, layout 12, matrix 6, roles 6, rules 9, settings 4). |
| `npm run test:php` | OK (507 tests, 3135 assertions). |

Viewport matrix (real WordPress admin, both directions, measured with
`getBoundingClientRect`, not screenshots):

| Viewport | 1440×900 | 1280×800 | 768×1024 | 390×844 | 360×800 |
|---|---|---|---|---|---|
| Docked sider + app bar beside it | yes | yes | n/a (sider hidden) | n/a | n/a |
| Sider pinned to viewport height, footer-free | yes | yes | n/a | n/a | n/a |
| Shell flush with admin content box | yes | yes | yes | yes | yes |
| No horizontal page overflow | yes | yes | yes | yes | yes |
| App bar reserves the real admin-bar height | yes | yes | yes (46 px, bar absolute) | yes | yes |
| No dead band once the bar scrolls away | yes | yes | yes | yes | yes |
| Top-bar language switch on screen (since removed — see section 4) | yes | yes | yes | yes | yes |
| Positions identical at top / middle / page end | yes | yes | yes | yes | yes |

Admin-bar states actually exercised: visible and fixed (desktop, 1440×900 and
1280×800); visible and `position: absolute` (small screens at scroll 0); and
scrolled out of view (small screens at scroll ≥ 600). A state where WordPress
`display: none`s the admin bar could not be produced on this install (WP 7.1.4
only makes it `position: absolute` on small screens and hides it via the user
profile preference, which would need a second account); the measurement unit
tests cover the absent and hidden branches directly.

Regression risks: the sider is now `position: fixed`, so a future global CSS
rule that sets `transform`/`filter`/`perspective` on an ancestor of `#arm-root`
would change its containing block; the measured insets assume the plugin stays
mounted inside `#wpcontent`.

Unverified: the E2E matrix ran in Electron (Chrome 157 engine) against the
local WordPress 7.1.4 install; a real iOS/Android device was not exercised, and
the collapsed WordPress admin menu (folded state) was not part of the runs.

## 4. Correction Record — RTL/LTR Placement and WordPress Language Integration (2026-11-19)

Owner-approved correction of the same shared shell, after the 2026-11-18 work.
It fixes desktop placement in both WordPress admin languages, the mobile
drawer side, and replaces the plugin's own language switch with WordPress'
admin language as the single source of truth. No redesign and no other
behaviour was touched.

### 4.1 Root causes confirmed by implementation

| # | Symptom | Confirmed cause |
|---|---|---|
| 1 | English (LTR) desktop: shell, sidebar and header ran under the native WordPress menu; the menu and plugin overlapped | The shell answered to **two** direction sources. The plugin kept its own language preference (localStorage + top-bar switch) and derived direction from the language *name*, while the native menu's side comes from WordPress' `is_rtl()`. With the panel in English on the Persian admin, the fixed sider's `inset-inline-start` and the content pull-in were resolved LTR, so the inset landed on the physical *right* while WordPress had already reserved the physical *left* — the shell was drawn inside the area the menu occupies. |
| 2 | The same overlap in reverse (panel RTL on an LTR admin) | Same cause, mirrored. Nothing measured where the docked menu actually was; the geometry only ever cancelled `#wpcontent`'s padding. |
| 3 | `#arm-root`'s CSS direction did not follow the React state at all | `global.scss` set `#arm-root { direction: inherit; }`. A CSS declaration beats the `dir` attribute React wrote, so every logical inset inside the shell resolved against the WordPress admin page's direction instead of the panel's — the exact mismatch above, made permanent. |
| 4 | Persian (RTL) mobile: drawer opened from the wrong side and could sit partly outside the viewport | MUI portals the temporary drawer's paper to `<body>`, i.e. outside `#arm-root`. The `anchor` was chosen from the panel language while the portaled paper carried no direction of its own, so it inherited the admin page's. Anchor and transform disagreed, and no `maxWidth` capped the paper at the viewport. |
| 5 | Mobile drawer pushed down / taller than the viewport after scrolling | Both papers used `--wp-admin--admin-bar--height`, which WordPress leaves set at 46 px after it switches the bar to `position: absolute` on small screens and it scrolls away (the KI-16 defect, still present on the drawer path). |
| 6 | RTL desktop: the fixed sidebar sat one scrollbar (15 px) inside the native menu, while the shell itself was flush | `measureDrawerInset()` measured the right-hand inset against `documentElement.clientWidth`. `position: fixed` offsets resolve against the initial containing block, whose right edge sits at the *viewport* edge — and on an RTL document the vertical scrollbar is painted on the LEFT, so the inset came out one scrollbar short and the sidebar overlapped the menu by exactly that amount. The defect only appeared once a page grew a scrollbar (the guide route), which is why it surfaced at "scrolled"/"page end" and not at the top of a short page. |
| 7 | Language: two competing switches, and a stored preference that could contradict WordPress | The plugin owned an independent Persian/English toggle, persisted it, and seeded i18next from it, so the plugin language, the direction and the WordPress admin language could all disagree. |

### 4.2 Corrections implemented

- **WordPress is the only language/direction source** (`contexts/wpLocale.js`, new):
  `language` comes from `ARM_CONFIG.locale` (`get_user_locale()`) and
  `direction` from `ARM_CONFIG.isRtl` (`is_rtl()`) — never from the language
  name, because a translated locale can still be LTR and WordPress is the
  authority on how it laid out the page. Resolution runs on mount, so a
  locale change in WordPress is picked up on the next page load.
- **Independent language switch removed** (`AppLayout.js`): the top-bar
  `ToggleButtonGroup` (`language-toggle*`) is gone. No selector was added
  elsewhere. `LanguageContext` is now read-only and exposes `{ language,
  direction }`; the localStorage persistence that fed it is gone, so no
  plugin-side preference can override the admin language. `i18n/index.js`
  seeds the bundle from `ARM_CONFIG.locale` (fallback `fa`), and both locale
  files — all `fa`/`en` keys, including the User Guide — are untouched.
- **Direction scoped to the plugin** (`App.js`): `dir`/`lang` are written on
  `#arm-root`, never on `<html>`. Flipping the document direction would have
  flipped WordPress' own menu and margins while leaving its RTL stylesheet in
  place — the state that put the shell under the menu. The MUI theme, the
  emotion cache (`arm-rtl`/`arm-ltr`) and the snackbar anchor all follow the
  resolved direction.
- **Physical placement from live measurement** (`wpAdminChrome.js`):
  `measureAdminMenu()` reports the docked menu's rectangle and derives its
  side from where it physically is (`rect.left + width/2` against the layout
  viewport), not from a direction flag; `measureShellClearance()` publishes
  the extra physical margin the shell needs so it can never start inside that
  rectangle; `measureDrawerInset()` measures the RTL inset from
  `window.innerWidth`, because a fixed element's right offset is resolved
  against the initial containing block, whose right edge is the viewport edge
  even when the RTL scrollbar removes 15 px from the block's width. That value
  is also stable across a scrollbar appearing, so the sidebar no longer needs
  a resize event after navigating to a long page.
- **Shell** (`AppLayout.js`, `global.scss`): the row carries `dir={direction}`;
  both drawer papers carry the direction explicitly (the temporary one is
  portaled outside `#arm-root`); the temporary drawer's `anchor` is the
  WordPress side, capped with `maxWidth: 100vw`; both papers take their
  top/height from the measured admin-bar offset instead of the stale WordPress
  variable; `#arm-root { direction: inherit }` is removed so the attribute
  wins; the pull-in is physical (`--arm-wp-inset-left/right` plus
  `--arm-shell-clearance-left/right`) and no direction can swap the terms.
- **Test-only language bridge** (`cypress.config.js`, `cypress/support/commands.js`):
  `getWpUserLocale`/`setWpUserLocale` write the same `locale` user meta the
  profile screen writes, through `update_user_meta()` from a PHP CLI call that
  boots `wp-load`. The call is asynchronous (a synchronous child blocks
  Cypress' event loop and turns a slow PHP boot into a spurious `cy.task`
  timeout) and runs with `xdebug.mode=off`, 30 s timeout and 1 MiB buffer.
  Each spec restores the locale it found.

### 4.3 Files changed

| File | Why |
|---|---|
| `assets/src/contexts/wpLocale.js` | New: resolve language/direction from `ARM_CONFIG` (`get_user_locale()`, `is_rtl()`). |
| `assets/src/contexts/LanguageContext.js` | Read-only context; no `setLanguage`. |
| `assets/src/i18n/index.js` | Initial language from the WordPress locale instead of a stored preference. |
| `assets/src/App.js` | `dir`/`lang` on `#arm-root`; theme, emotion cache and snackbar follow the WordPress direction. |
| `assets/src/components/layout/AppLayout.js` | Language switch removed; `dir` on the shell; WordPress-side drawer anchor; direction on both papers; measured bar offset on the drawer path. |
| `assets/src/components/layout/wpAdminChrome.js` | `measureAdminMenu`, `measureShellClearance`, scrollbar-correct `measureDrawerInset`, clearance variables. |
| `assets/src/styles/global.scss` | `direction: inherit` removed; physical inset + clearance margins. |
| `cypress.config.js`, `cypress/support/commands.js` | WordPress locale bridge (async, xdebug off) + `cy.wpAdminLocale()`. |
| `cypress/component/App.cy.js`, `cypress/component/AppLayout.cy.js` | Direction from the WordPress context; no language switch; measurement units including the physical menu side. |
| `cypress/e2e/layout/admin-shell.cy.js` | Real-admin matrix: both languages × five viewports × top/scrolled/end, plus drawer, keyboard and language assertions. |
| `cypress/e2e/guide/user-guide.cy.js` | Guide spec follows the WordPress language instead of the removed switch. |
| `docs/KNOWN-ISSUES.md`, `docs/CHANGELOG.md` | This record and the release note. |

### 4.4 Verification

| Command | Result |
|---|---|
| `npm run build` | exit 0; `webpack 5.107.2 compiled with 3 warnings` — the three pre-existing bundle-size warnings, none new. |
| `npx cypress run --component` | 11 specs, **85/85 passing**. |
| `node cypress/run-e2e-with-proxy-bypass.js --spec cypress/e2e/layout/admin-shell.cy.js` | **16/16 passing**. |
| `node cypress/run-e2e-with-proxy-bypass.js` (full suite) | **9 specs, 64/64 passing**, exit 0, 14 min 42 s (dashboard 4, audit 5, attribution 6, guide 8, layout 16, matrix 6, roles 6, rules 9, settings 4). |
| `npm run test:php` | `OK (507 tests, 3135 assertions)` — no PHP file changed. |

Viewport matrix (real WordPress admin, measured with `getBoundingClientRect`):

| Viewport | 1440×900 | 1280×800 | 768×1024 | 390×844 | 360×800 |
|---|---|---|---|---|---|
| LTR: menu docked left, shell starts after it | yes | yes | n/a (menu off-canvas) | n/a | n/a |
| RTL: menu docked right, shell ends before it | yes | yes | n/a | n/a | n/a |
| Same placement at top / scrolled / page end | yes | yes | yes | yes | yes |
| No horizontal page overflow | yes | yes | yes | yes | yes |
| Docked sider and app bar beside it, bar on top | yes | yes | n/a | n/a | n/a |
| Drawer opens from the WordPress side, inside the viewport | n/a | n/a | n/a | yes | yes |
| Backdrop, Escape key and drawer navigation | n/a | n/a | n/a | yes | yes |
| No plugin language switch anywhere in `#arm-root` | yes | yes | yes | yes | yes |
| Plugin language/direction follows the WordPress admin language | yes | yes | yes | yes | yes |

Languages exercised: Persian (`fa_IR`, RTL) and English (`en_US`, LTR), both
through the WordPress user locale, each spec restoring the locale it found.
The specs name the Persian locale explicitly instead of "site default": the
site default is an install-level setting an administrator can change, and the
matrix must not depend on it.

Limitations: the runs used Electron (Cypress' bundled Chromium) headless
against the local WordPress on WAMP; no real iOS/Android device and no
Firefox/Safari were exercised. The collapsed (folded) WordPress admin menu
state was not part of the matrix. The overlay-scrollbar case (scrollbar
width 0) is covered by the same measurement logic but was not reproducible in
this browser profile.

## 5. Correction Record — Responsive Tables and Localized Guide Screenshots (2026-11-19)

Owner-approved addition on top of the RTL/LTR correction (§4). Two independent
objectives: make every data table usable on narrow viewports without hiding
columns, and serve the User Guide screenshots from the WordPress admin
language's own folder. No redesign, no new feature, no backend change.

### 5.1 Table/list inventory (every surface inspected)

| Page | File | Surface | Columns | Change |
|---|---|---|---|---|
| Dashboard | `assets/src/pages/DashboardPage.js` | Stat cards, role-distribution bars, recent-activity list (vertical list, not tabular) | — | None needed: the list wraps and never scrolls sideways; verified at 360×800. |
| Permission Matrix | `assets/src/pages/MatrixPage.js` | MUI `DataGrid` in a 600 px `Paper` | role/capability + one column per role | None: reference implementation. The grid already scrolls inside `.MuiDataGrid-virtualScroller`; behaviour unchanged and re-verified. |
| Roles | `assets/src/pages/RolesPage.js` | `roles-table` | 5 | Wrapped in `ResponsiveTable`, min 640 px. |
| Source Attribution — resolved | `assets/src/pages/AttributionPage.js` | resolved table | 6 | Wrapped, min 900 px. |
| Source Attribution — baseline | `assets/src/pages/AttributionPage.js` | baseline table | 6 | Wrapped, min 900 px. |
| Audit Log | `assets/src/pages/AuditPage.js` | `audit-table` | 6 | Wrapped, min 880 px. |
| Rule Builder | `assets/src/pages/RulesPage.js` | `rules-table` | 6 | Wrapped, min 820 px. |
| Settings | `assets/src/pages/SettingsPage.js` | Form only | — | None needed. |
| User Guide | `assets/src/pages/UserGuidePage.js` | Figures, lists, contents panel | — | None needed (its own responsive layout is unchanged). |
| Dialogs (`RuleFormDialog`, create/override/confirm dialogs) | `assets/src/components/**` | Forms | — | None needed. |

### 5.2 Root causes

1. **No scroll container.** Roles, both Attribution tables, Audit and Rules
   rendered `<Table>` directly inside a `Paper`. MUI's `TableContainer` (the
   `overflow-x: auto` scroll port) was never used, so the table had no place
   to overflow *into*.
2. **The table squeezed instead of scrolling.** With `width: 100%` and no
   minimum width, a 6-column table at 360 px compressed its columns until cell
   content was clipped.
3. **Unbreakable content escaped the `Paper`.** Monospace role/capability keys,
   IP addresses and `nowrap` dates cannot shrink, so the table grew past the
   `Paper` and the whole admin page gained horizontal overflow - the page
   (not the table) became the scroller.

### 5.3 Implementation

- **New shared wrapper** `assets/src/components/common/ResponsiveTable.js`:
  a `TableContainer` that
  - applies the page's `minWidth` to the inner `<table>` (via
    `& > .MuiTable-root`), so columns keep their width instead of collapsing;
  - owns the overflow (`overflow-x: auto`, `maxWidth: 100%`), so scrolling is
    confined to the table's column and the page never scrolls sideways;
  - enables touch scrolling (`-webkit-overflow-scrolling: touch`);
  - is a keyboard-reachable, named region (`role="region"`, `aria-label` from
    the page's own translated title, `tabIndex={0}`, visible focus ring);
  - inherits the panel direction, so RTL scrolls from the right edge and LTR
    from the left with no extra rules;
  - publishes `--arm-table-min-width` so layout tests can measure the declared
    minimum instead of duplicating it.
- **Applied to the five plain tables** listed above (Roles 640, Attribution
  resolved/baseline 900 each, Audit 880, Rules 820). No table content, column,
  action, filter, pagination, selection control or test id changed; only the
  scroll host was added, and it carries its own `*-table-scroll` /
  `attribution-*-scroll` test ids.
- **Matrix untouched**: its `DataGrid` is the reference behaviour (it scrolls
  inside its own virtual scroller and keeps `minWidth` per column).

### 5.4 Part B — Localized User Guide screenshots

- **Asset layout (owner-provided):** `assets/guide/en/` and `assets/guide/fa/`,
  each with the same twelve names: `overview.png`, `dashboard.png`,
  `matrix.png`, `matrix-save.png`, `roles.png`, `roles-create.png`,
  `attribution.png`, `attribution-baseline.png`, `audit.png`, `rules.png`,
  `rules-form.png`, `settings.png`. At the time of this record the flat
  `assets/guide/*.png` originals were kept as a fallback — **superseded by §6**,
  which removed that fallback entirely: each language folder is now an
  independent source. Nothing was renamed, moved, overwritten or deleted.
- **Selection** (`GuideScreenshot.js`): the webpack context became recursive
  and builds `imagesByLanguage` (`en`, `fa`, `shared`) keyed on the file name.
  The language comes from `LanguageContext`, i.e. `ARM_CONFIG.locale`
  (`get_user_locale()`), and `guideScreenshotPath(name, language)` returns
  `assets/guide/<language>/<name>.png`. Each figure now publishes
  `data-screenshot-language` and `data-screenshot-path` for tests and reviewers.
  Captions, alt text, section structure, contents navigation and screenshot
  assignments are unchanged.
- **Asset discrepancy (reported, not hidden):** the twelve files in `en/` and
  the twelve in `fa/` are currently **byte-identical** to each other and to the
  flat originals (same MD5 for every pair). The wiring is complete and correct,
  but the two languages cannot yet show *different pictures* until distinct
  Persian captures replace the copies in `assets/guide/fa/`. Because webpack
  names assets by content hash, the production bundle therefore emits **12**
  unique image assets from the 36 source files (deduplicated), not 24.

### 5.5 Verification

| Command | Result |
|---|---|
| `npm run build` | exit 0; `webpack 5.107.2 compiled with 3 warnings` (the pre-existing bundle-size warnings); `dist/*.png` = 12 unique files. |
| `npx cypress run --component` | 12 specs, **95/95 passing** (adds `ResponsiveTable.cy.js` 5/5 and 4 new guide-screenshot tests). |
| `node cypress/run-e2e-with-proxy-bypass.js --spec cypress/e2e/layout/responsive-tables.cy.js` | **9/9 passing** (2 languages × 4 viewports for Roles/Audit/Rules, plus the Attribution overflow check). |
| `node cypress/run-e2e-with-proxy-bypass.js --spec cypress/e2e/guide/user-guide.cy.js` | **8/8 passing**, including the `assets/guide/en|fa` path and decode assertions. |
| `node cypress/run-e2e-with-proxy-bypass.js` (full suite) | **10 specs, 73/73 passing**, exit 0. |
| `npm run test:php` | `OK (507 tests, 3135 assertions)`; no PHP file changed. |

Table matrix (real WordPress admin, measured with `getBoundingClientRect` and
`scrollLeft`, both directions):

| Viewport | 1440×900 | 768×1024 | 390×844 | 360×800 |
|---|---|---|---|---|
| Every header and every row cell present (no hidden columns) | yes | yes | yes | yes |
| Table keeps its declared minimum width | yes | yes | yes | yes |
| Overflow scrolled inside the container | n/a (fits) | n/a (fits) | yes | yes |
| Last column reachable at the table's end side | yes | yes | yes | yes |
| No page-level horizontal overflow | yes | yes | yes | yes |
| Roles / Audit / Rules, RTL and LTR | yes | yes | yes | yes |

Limitations: this install has no attribution or baseline rows, so those two
tables are covered for the page-level contract in E2E and for their six-column
scroll contract in `cypress/component/AttributionPage.cy.js` (mocked rows);
they were not exercised with production data. Runs use Electron (Cypress'
bundled Chromium); no real touch device, Firefox or Safari was used. Cypress'
component harness does not let a test assign an inner element's `scrollLeft`
(it stays 0 even for a plain overflowing div), so the component tests assert
the overflow geometry and the live E2E asserts the real scrolling.

## 6. Correction Record — RTL Sidebar Alignment and Mobile Drawer Direction (2026-11-19)

Scope: the two residual RTL layout defects in the shared admin shell, plus a
confirmation of the locale-folder screenshot contract established in §5. No
redesign, no new feature, no backend change, and no change to the English/LTR
layout.

### 6.1 Defects and root causes

| # | Defect | Root cause |
|---|---|---|
| 1 | Persian RTL desktop: residual horizontal offset between the native WordPress admin menu and the plugin sidebar (a hairline seam, or a hairline overlap, along the sidebar's whole height) | The permanent sidebar is `position: fixed`, so its menu-facing edge is placed by a *measured* viewport inset (`--arm-drawer-inset`), and that inset - and the shell clearance it is derived from - was rounded to whole CSS pixels. The admin layout edge is only whole-pixel at 100% zoom with an integral menu/content width; at any other browser zoom, under DPR scaling, or with a fractional menu/content width the rounded inset put the sidebar up to 0.5 CSS px off the native menu's edge - a one-device-pixel light seam on a 2× display. The measurement path itself was already correct (scrollbar-aware, based on `innerWidth` and the live admin menu), which is why the sidebar was flush at 1440×900 with default zoom. |
| 2 | Persian RTL mobile: pressing the hamburger opened the drawer from the LEFT, it travelled across the whole screen and covered the page scrollbar (painted on the left in RTL) | Double RTL flip inside MUI's `Drawer`. The paper is docked by its PHYSICAL anchor (the `paperAnchorRight` class sets `right: 0`), but the Slide transition direction is derived from that anchor after `getAnchor()` maps horizontal anchors to the opposite side in RTL (`oppositeDirection[anchorInvariant]`). Passing the physical anchor `right` therefore docked the paper on the right while computing the entry transform for `left`: the drawer started one full viewport to the left and slid rightwards into place, sweeping over the scrollbar. The resting position was right, so only the opening animation was wrong. |
| 3 | Guide screenshots could be served from a shared, language-neutral set (`assets/guide/*.png`) as a fallback | The webpack context was recursive over the whole `guide/` tree and keyed every file it found, including flat ones, as a last-resort source. That made the two language folders implicitly interchangeable (and would have made a picture added to one language's folder available to the other). |

### 6.2 Corrections

- **`assets/src/components/layout/AppLayout.js`** - the temporary drawer now
  states its Slide transition direction explicitly, in the same physical terms
  as its anchor (`isRtl ? 'left' : 'right'`). Slide's `'left'` means "enter
  from the right", so the animation and the physical anchor agree. In LTR the
  passed value is exactly what MUI already computed, so English is unchanged.
  Nothing else in the drawer (backdrop, Escape, navigation, `keepMounted`,
  width, admin-bar offset) was touched.
- **`assets/src/components/layout/wpAdminChrome.js`** - `measureDrawerInset()`
  and `measureShellClearance()` publish sub-pixel values (two decimals, for
  float noise only) instead of `Math.round()`ed whole pixels. No negative
  margin, no viewport-specific override, no change to the sidebar width, the
  content area or the shell geometry.
- **`assets/src/components/guide/GuideScreenshot.js`** - the single recursive
  context was replaced by two independent ones (`assets/guide/en`,
  `assets/guide/fa`). `guideScreenshotImage()` resolves only from the active
  language's own context: no `shared` set, no fallback to the other language's
  folder, and a missing localized file renders the labelled placeholder naming
  the exact expected path. File names, guide content, captions, alt text and
  navigation are unchanged, and no screenshot file was moved, renamed,
  modified or deleted.
- **Tests** - `cypress/e2e/layout/admin-shell.cy.js` now asserts (a) that the
  docked sidebar's menu-facing edge equals WordPress' own menu edge to within
  0.05 px in both directions, and (b) by sampling every frame of the opening
  transition, that the drawer starts completely outside its anchor edge and
  never travels in from the opposite side, stays inside the viewport, leaves the
  RTL scrollbar strip uncovered, and keeps the backdrop/Escape/navigation
  contracts. `cypress/component/AppLayout.cy.js` adds a fractional-layout test
  proving the inset is not rounded to whole pixels.

### 6.3 Verification

| Command | Result |
|---|---|
| `npm run build` | exit 0; `webpack 5.107.2 compiled with 3 warnings` (the pre-existing bundle-size warnings); `dist/*.png` = 12 unique files (the `en/` and `fa/` sources are byte-identical today, so webpack deduplicates the emitted bytes; each language still resolves its own source module). |
| `npx cypress run --component` | 12 specs, **97/97 passing** (adds the sub-pixel inset test to `AppLayout.cy.js` - now 19/19 - and the no-fallback resolution test to `UserGuidePage.cy.js` - now 18/18). |
| `node cypress/run-e2e-with-proxy-bypass.js --spec cypress/e2e/layout/admin-shell.cy.js` | **16/16 passing**, 0 screenshots (no retry needed). |
| Same spec with the transition-direction fix temporarily removed | **fails**: `RTL: the drawer starts outside the RIGHT edge: expected false to be true` - the new assertion genuinely discriminates the defect. LTR stayed green. |
| `node cypress/run-e2e-with-proxy-bypass.js` (full suite) | **10 specs, 73/73 passing**, exit 0. One unrelated spec (`rules/rule-builder.cy.js`) needed its configured run-mode retry twice (the failing attempts left screenshots); its retried tests pass, and that spec does not touch the shell. |
| `npm run test:php` | `OK (507 tests, 3135 assertions)`; no PHP file changed. |

Shell matrix (real WordPress admin, `getBoundingClientRect` against WordPress'
own `#adminmenuwrap` box):

| Viewport | 1440×900 | 768×1024 | 390×844 | 360×800 |
|---|---|---|---|---|
| RTL desktop: sidebar flush with the native menu (≤0.05 px), top / scrolled / page end | yes | n/a (no docked sidebar) | n/a | n/a |
| LTR desktop: same contract, unchanged | yes | n/a | n/a | n/a |
| RTL mobile: drawer enters from and rests on the RIGHT edge, inside the viewport, scrollbar strip uncovered | n/a | yes | yes | yes |
| LTR mobile: drawer still enters from and rests on the LEFT edge | n/a | yes | yes | yes |
| Backdrop, Escape-to-close and drawer navigation | n/a | yes | yes | yes |

Additional widths measured during diagnosis (flush to the native menu to
≤0.01 px in every case, RTL): 1920×1080, 1280×800, 1024×900, 940×900 and
901×900 (the last two are inside WordPress' auto-fold band, where the native
menu is 36 px wide), plus the explicitly folded menu at 1440×900.

### 6.4 Limitations

- All runs use Electron (Cypress' bundled Chromium) headless against the local
  WordPress on WAMP; no Firefox, Safari or real touch device was exercised.
- The sub-pixel offset is a *fractional-layout* effect, so it is proven by a
  component test that builds a fractional (160.4 px) admin layout, not by a
  browser zoom run: Cypress cannot change the browser zoom or the device pixel
  ratio of its bundled browser. At 100% zoom in that browser the sidebar edge
  and the native menu edge were already measured as identical.
- The `en/` and `fa/` screenshot files remain byte-identical, so both languages
  currently display the same pictures and the bundle emits 12 unique images
  instead of 24. The two folders are independent sources regardless (proven by
  the separate webpack contexts, the per-language path/placeholder contract and
  the component/E2E assertions); the owner replaces each folder independently
  and rebuilds.

## 7. Correction Record — RTL Desktop Sidebar Gap and Browser Zoom Stability (2026-11-20)

Scope: the two defects that survived §6 - a horizontal gap between the native
WordPress admin menu and the plugin's desktop sidebar in Persian/RTL, and a
sidebar that kept a stale offset after a browser zoom step. No redesign, no new
feature, no backend change, and no change to the English/LTR layout at the
same configuration.

### 7.1 Defects and root causes

| # | Defect | Root cause |
|---|---|---|
| 1 | Persian RTL desktop: the permanent sidebar stands a fixed distance away from the native admin menu, at every viewport size, in a real browser (not in the Cypress suite) | The inset that places the viewport-fixed sidebar was computed as `window.innerWidth - contentRight`. On an RTL admin page Chrome paints its *classic* scrollbar on the LEFT, so the fixed containing block ends at `documentElement.clientWidth` (15 CSS px short at 100 %, and `15 / zoom` at any other step) while `innerWidth` still includes that scrollbar. The plugin's own `#wpcontent`/`#adminmenuwrap` boxes are measured in the `clientWidth` space, so the arithmetic mixed two coordinate spaces and pushed the sidebar one scrollbar away from the menu. Cypress' Electron browser uses overlay scrollbars (width 0), which made `innerWidth === clientWidth` there - the reason the suite reported the sidebar flush while the owner kept seeing a seam. |
| 2 | Browser zoom: after a zoom step that crosses WordPress' auto-fold breakpoint the sidebar jumps toward the centre of the page and stays there (no gap on one side, a large gap on the other) | The inset was re-measured only on `resize` (and scroll). A zoom step fires `resize` *before* WordPress' own responsive script and media queries fold the menu (160 px -> 36 px) and pull `#wpcontent` in to match; no further event fires for that reflow. The one measurement therefore captured the *pre-zoom* chrome and the fixed sidebar kept the unfolded inset against the folded menu. Measured in the real browser: 124.004 CSS px of permanent gap at 150 % zoom, still there after 4 s. |
| 3 | Sub-pixel seam / overlap at fractional edges (carried over from §6) | The measured inset and clearance were rounded to whole CSS pixels, so any fractional admin edge (zoom, DPR scaling, fractional menu width) left up to 0.5 CSS px of light seam or overlap along the sidebar's whole height. |

### 7.2 Corrections

- **`assets/src/components/layout/wpAdminChrome.js` - measure the edges the
  browser will actually use (F-RTL-6).** `measureFixedEdges()` reads a
  zero-height `position: fixed; left: 0; right: 0` probe rendered inside the
  shell, so `measureDrawerInset()` subtracts in the sidebar's own coordinate
  space (the fixed containing block's padding box) instead of `innerWidth`.
  No scrollbar arithmetic is written anywhere: the browser reports the edges,
  and the result is correct at every zoom level, DPR, scrollbar style and
  writing direction. `innerWidth` remains only as the fallback for callers
  without the shell mounted (unit tests, the pre-mount frame).
- **`assets/src/components/layout/AppLayout.js` - render the probe
  (`id="arm-fixed-probe"`) as an invisible, interaction-free sibling of the
  drawer papers, inside the same shell**, so it shares the drawer's containing
  block and can never disagree with it.
- **`useWpAdminChrome()` - converge instead of trusting one reading.** The
  effect now re-measures on a rAF pair after mount, then at 120 ms and 400 ms
  (the window in which WordPress' responsive script rewrites the chrome),
  and additionally whenever `#wpcontent`, `#wpbody-content`,
  `#adminmenuwrap`, `#arm-root` or `#wpadminbar` change size
  (`ResizeObserver`), on `visualViewport` resize, and on a
  `(resolution: <DPR>dppx)` media-query change that catches zoom steps which
  leave the CSS size untouched. Writes are still skipped when a value is
  unchanged, so the observers cannot feed themselves.
- **Sub-pixel precision retained** for the inset and the shell clearance
  (two decimals, for float noise only), so a fractional admin edge cannot
  leave a hairline seam.

### 7.3 Files changed

- `assets/src/components/layout/wpAdminChrome.js` (probe-based measurement,
  settle chain, observers, sub-pixel values).
- `assets/src/components/layout/AppLayout.js` (the fixed probe, unchanged
  drawer geometry).
- `cypress/component/AppLayout.cy.js` (probe-edge and fractional-inset tests).
- `cypress/e2e/layout/admin-shell.cy.js` (sub-pixel flush assertion,
  `re-anchors the sidebar when WordPress folds the menu after the page has
  settled` in both languages).
- `docs/CHANGELOG.md`, this record.

### 7.4 Verification

| Command | Result |
|---|---|
| `npm run build` | exit 0; `webpack 5.107.2 compiled with 3 warnings` (the pre-existing performance warnings). |
| `npx cypress run --component` | 12 specs, **99/99 passing** (`AppLayout.cy.js` 21/21, including the probe-edge and sub-pixel inset tests). One first attempt aborted before any test ran (Cypress' Electron tab failed to connect); the rerun and the full suite were green. |
| `node cypress/run-e2e-with-proxy-bypass.js --spec cypress/e2e/layout/admin-shell.cy.js` | **18/18 passing**, 0 screenshots on the successful run. |
| `npm run test:php` | `OK (507 tests, 3135 assertions)`; no PHP file changed. |

Real-browser zoom matrix (the machine's own Chrome 157, driven through the
`chrome://settings` page-zoom preference - the same setting `Ctrl` `+`/`-`
changes - against the local WordPress at `http://projects.test`, Persian/RTL
admin, sidebar measured against WordPress' own `#adminmenuwrap` box):

| Zoom | CSS viewport | Native menu | `--arm-drawer-inset` | Sidebar edge - menu edge | Time to settle |
|---|---|---|---|---|---|
| 150 % | 949 px | 36 px (auto-folded) | 36 px | 0.000 px | 284 ms |
| 125 % | 1139 px | 160 px | 160 px | 0.000 px | 286 ms |
| 100 % | 1424 px | 160 px | 160 px | 0.000 px | 289 ms |
| 80 % | 1780 px | 160 px | 160 px | 0.000 px | 282 ms |
| 67 % | 2136 px | 159.98 px | 159.98 px | 0.023 px | 290 ms |
| back to 100 % | 1424 px | 160 px | 160 px | 0.000 px | 313 ms |

At 100 % the same browser reports `innerWidth` 1424 and `clientWidth` 1409, and
the probe's edges report 1409 - the 15 px that defect 1 used to add to the
gap. Before the correction the same run measured a **-124.004 px** overlap at
80 % and a **+124 px** gap at 150 %, neither of which changed within 4 s.

### 7.5 Limitations

- The zoom matrix was measured at device pixel ratio 1 in Chrome on Windows;
  macOS/Linux overlay scrollbars and a 2x display were not exercised, although
  the probe makes the arithmetic independent of both.
- Cypress cannot change its own browser's zoom, so no Cypress spec asserts it;
  the zoom evidence above is an out-of-band CDP measurement against the same
  build, and the regression guards in the suite are the probe-edge component
  test and the fold re-anchor E2E test.
- A background tab produces no frames, so while the plugin's page is not
  visible Chrome delivers neither `ResizeObserver` callbacks nor the
  rAF-driven measurement; the first frame after the tab is shown re-measures
  and converges (observed while building this audit: the "silent" zoom change
  was entirely a background-tab artefact).

## 8. Correction Record — Mobile Drawer Application Boundary (2026-11-20)

Scope: where the mobile navigation drawer opens and how large its area is, in
both admin languages. The drawer now belongs to the plugin application - it
starts below the plugin's own top bar and is bounded by the plugin shell -
instead of being placed against the browser viewport. No redesign, no change to
the desktop shell, and no change to the English LTR direction of the drawer.

### 8.1 Defect and root causes

| # | Defect | Root cause |
|---|---|---|
| 1 | The mobile drawer STARTED below the native WordPress admin bar, covering the plugin's own top bar | The temporary `Drawer` is portaled to `<body>` and positioned with `top: <admin bar height>`. That is the bottom edge of the native admin bar - which is exactly where the plugin's sticky top bar begins, so the drawer's own header replaced the application's toolbar for as long as it was open. The drawer used the *WordPress* chrome as its reference instead of the plugin shell it belongs to. |
| 2 | The drawer's right edge sat on the browser viewport's outer right edge, over the page scrollbar | The paper's anchor side was the viewport (`right: 0` on a viewport-fixed box), never the shell's edge. With a classic scrollbar the layout viewport is 15 CSS px narrower than `window.innerWidth` (`15 / zoom` at other zoom steps), so the drawer ended exactly on the strip the scrollbar occupies. MUI's default scroll lock made it worse: it hides that scrollbar and compensates with 15 px of body padding, so while the drawer was open the fixed containing block became `innerWidth` and the drawer rested 15 px outside the application area. |
| 3 | The OPENING ANIMATION started from the viewport edge and painted across the scrollbar strip | Slide translates the paper a full drawer width outwards from its resting position. The resting position was already outside the application area (defect 2), and nothing clipped the translated paper, so the first frames of every opening painted over the scrollbar strip. |

Measured before the correction (real Chrome 157, Persian/RTL admin, drawer
open, 390x844): plugin top bar `0..375` x `46..102`; paper `140..390` x
`46..844`; backdrop the whole viewport `0..390` x `0..844`; body
`padding-right: 15px`; `clientWidth` 390 = `innerWidth` (scrollbar hidden by
the lock); first animation frame `left: 390`.

### 8.2 Corrections

- **`assets/src/components/layout/wpAdminChrome.js`** - new
  `measureAppBarBottom()` reads the bottom edge of the plugin's own top bar
  (`id="arm-appbar"`) in viewport pixels, and publishes it as
  `--arm-appbar-bottom`. `useWpAdminChrome()` now returns
  `{ offset, drawerInset, appBarBottom }` because the portaled paper cannot
  read custom properties declared on the plugin root; `publishInsets()`
  measures before it publishes, so the numbers exist even when the root does
  not. This is the same measurement path the desktop sidebar already uses - no
  second source of layout offsets.
- **`assets/src/components/layout/AppLayout.js`** (temporary drawer only):
  - `disableScrollLock` - the page keeps its own scrollbar, so no scroll-lock
    body padding and no layout viewport that grows under the drawer.
  - `contain: paint` on MUI's modal root - it spans the layout viewport (so it
    stops at the scrollbar) and now clips the drawer papers to it. That is
    what keeps the entry frames, which start a full drawer width outside the
    boundary, from painting over the scrollbar strip.
  - paper: `top` = measured top-bar bottom, `height` =
    `calc(100vh - <top-bar bottom>)`, inline-start edge = the measured
    `--arm-drawer-inset` value (0 when the shell is flush, as it is on small
    screens), `maxWidth: 100%`.
  - backdrop: same band as the drawer (`top` = top-bar bottom, height =
    viewport minus that), so it dims the plugin application instead of
    WordPress' chrome.
  - No hard-coded `top`/`right`, no negative margins, no viewport-specific
    offsets. Backdrop, focus trap, Escape, backdrop click and navigation are
    unchanged (they are MUI's modal behaviour, untouched).
- **`cypress/component/AppLayout.cy.js`** - the drawer anchor test now asserts
  the paper against the plugin top bar instead of `window.innerWidth`, and a
  new test places a real 32 px admin bar above the shell and asserts the paper
  starts at the top bar's bottom (not the admin bar's), reaches the viewport
  bottom, stops on the shell's edge, that the modal root clips it, and that
  the backdrop starts under the same bar.
- **`cypress/e2e/layout/admin-shell.cy.js`** - the mobile drawer test now
  asserts: paper top = plugin top bar bottom, paper bottom = layout viewport
  bottom, paper edge = the plugin top bar's edge (replacing an assertion that
  named `innerWidth`), the modal root spans exactly the layout viewport and
  clips, no drawer layer enters the scrollbar strip, the strip's own hit test
  does not resolve into the drawer, no body padding compensation (no scroll
  lock), the backdrop starts under the top bar, and the opening frames
  originate at the shell boundary in both directions. See §8.5: the first
  version of the boundary assertion used `clientWidth` as an edge, which is
  only true when the scrollbar is on the trailing side.

### 8.3 Verification

| Command | Result |
|---|---|
| `npm run build` | exit 0; `webpack 5.107.2 compiled with 3 warnings` (pre-existing performance warnings). |
| `npx cypress run --component` | 12 specs, **100/100 passing** (`AppLayout.cy.js` 22/22). |
| `node cypress/run-e2e-with-proxy-bypass.js --spec cypress/e2e/layout/admin-shell.cy.js` | **18/18 passing**. |
| `node cypress/run-e2e-with-proxy-bypass.js` (full suite) | dashboard, audit, guide, matrix and admin-shell specs green; the remaining specs were run separately (see limitations). |
| `npm run test:php` | `OK (507 tests, 3135 assertions)`; no PHP file changed. |

Measured after the correction in the same browser (Persian/RTL, paper and
plugin top bar, scrollbar 15 px present while the drawer is open):

| Viewport | Top bar | Drawer paper | Backdrop | First animation frame |
|---|---|---|---|---|
| 768x1024 | `0..753` x `46..110` | `503..753` x `110..1024` | `0..753` x `110..1024` | `left: 753` |
| 390x844 | `0..375` x `46..102` | `125..375` x `102..844` | `0..375` x `102..844` | `left: 375` |
| 360x800 | `0..345` x `46..102` | `95..345` x `102..800` | `0..345` x `102..800` | `left: 345` |

In every case the drawer's top equals the top bar's bottom, its outer edge
equals the top bar's edge (15 px inside `innerWidth`, i.e. clear of the
scrollbar), and its bottom equals the viewport bottom. English/LTR at the same
three viewports: paper `0..250` starting at the layout viewport's left edge,
same top/bottom contract, entry frames from `-250..0` (unchanged direction).
A hit test with the paper forced a full width past the shell boundary found
the backdrop, never the paper, at both `clientWidth - 6` and in the middle of
the scrollbar strip, proving the clip. Closed state: the modal is
`visibility: hidden` with no paper in the layout; Escape closes the open
drawer in all six runs.

### 8.4 Limitations

- The scrollbar strip is 0 px wide when the engine uses overlay scrollbars, and
  15 px wide when it paints a classic one; the assertions handle both (the
  strip checks simply do not run when there is no strip). Note that Cypress'
  Electron browser in this workspace DOES paint a classic scrollbar (see
  §8.5), so the earlier claim that it used overlay scrollbars was wrong. The
  15 px measurements were taken in the machine's own Chrome; no Firefox,
  Safari or real touch device was exercised.
- The full E2E suite exceeded the tool's single-command time limit during the
  admin-shell spec; the specs that had already completed were green and the
  remainder were run in a second pass.
- The drawer no longer locks page scrolling (that is what keeps the scrollbar
  visible and the layout viewport stable). The backdrop still blocks
  interaction, but a wheel over the dimmed area can scroll the page behind an
  open drawer.

### 8.5 Correction record - scrollbar-side assumption in the drawer boundary test (2026-11-20)

**Symptom.** A fresh full run of `cypress/e2e/layout/admin-shell.cy.js` failed
one test, consistently over three attempts:

`WordPress admin language: fa (rtl) - opens the mobile drawer from the
WordPress side, inside the viewport`

`modal root ends at the shell: expected 390 to be at most 375.05`

This was **not** a layout regression: it was a wrong assertion.

**Measured cause.** The assertion compared the modal root's right EDGE to
`documentElement.clientWidth`, which is a WIDTH. That is the same number only
when the classic scrollbar sits on the trailing (right) edge. In this
workspace, Cypress' Electron browser (Chromium 138) paints the RTL scrollbar
on the LEADING (left) edge, so the layout viewport is offset:
`document.documentElement.getBoundingClientRect()` = `left 15 .. right 390`
(`clientWidth` 375, `innerWidth` 390). MUI's modal root is `position: fixed;
inset: 0`, i.e. exactly that viewport, so its right edge is legitimately 390 -
the window's right edge, not the scrollbar's.

Measured with the drawer open at 390x844, Persian/RTL, drawer width 250:

| Element | `left..right` | Notes |
|---|---|---|
| window | `0..390` | `innerWidth` 390 |
| layout viewport (`documentElement`) | `15..390` | `clientWidth` 375, scrollbar strip `0..15` (left) |
| plugin top bar / shell | `15..390` | flush with the layout viewport |
| modal root | `15..390` | `contain: paint`, spans the layout viewport exactly |
| backdrop | `15..390` | `top` 102 = top bar bottom |
| drawer paper | `140..390` | rests on the shell edge, width 250 |
| scrollbar strip | `0..15` | `elementFromPoint(7.5, 422)` returns `html` - no drawer layer |

The strip is therefore occupied by the browser's own scrollbar and nothing
else: no drawer layer paints or intercepts it. The same page measured in the
installed Chrome (Chromium 158) puts the RTL scrollbar on the RIGHT instead
(`0..375` viewport, strip `375..390`, paper `125..375`), which is why the
original assertion passed there and only failed under Electron.

**Why the suite missed it.** The old limitation note claimed Cypress' Electron
used overlay scrollbars (strip width 0). With a 0 px strip the two coordinate
spaces coincide, so `clientWidth` and the viewport's right edge are the same
number and the wrong assertion was indistinguishable from the right one.

**Correction (tests only; no application code changed).**

- `cypress/e2e/layout/admin-shell.cy.js` now derives the boundary from the
  document element's rect (`layout`) and the scrollbar strip from whichever
  edge that rect leaves outside `innerWidth` (`scrollbarStrips()`), so it is
  correct on either physical side and with overlay scrollbars. It asserts: the
  strip's total width equals `innerWidth - clientWidth`; the modal root's left
  and right edges equal the layout viewport's; no drawer layer (modal root,
  backdrop, paper) overlaps the strip; a hit test at the strip's centre does
  not land inside the drawer; the paper stays inside the layout viewport.
  The paper-to-shell-edge, top, bottom, backdrop-top, clip, opening-frame,
  Escape and navigation assertions are unchanged.
- `cypress/component/AppLayout.cy.js` uses the document element's edges instead
  of `0`/`window.innerWidth` for the same two bounds.

**Re-verified** (drawer open, real WordPress admin): `admin-shell.cy.js`
**18/18 passing** (fa and en, 1440x900, 1280x800, 768x1024, 390x844, 360x800),
`AppLayout.cy.js` **22/22 passing**.

## 9. Future Review Policy

These items should be managed according to the following principles:

1. **No immediate remediation requirement:** The presence of an item in this document does not prevent work on subsequent releases.
2. **Change-driven review:** Revisit an item when a future task touches the relevant code, documentation, or infrastructure.
3. **Risk-based prioritization:** Security, data integrity, permission correctness, and actual user-facing failures take precedence over cosmetic or theoretical improvements.
4. **No unnecessary redesign:** Prefer the smallest compatible correction over broad architectural changes.
5. **Backward compatibility:** Any future correction must preserve existing approved behavior unless a separate product decision authorizes a change.
6. **Evidence-based closure:** Mark an item resolved only after the relevant implementation and verification have been completed.
7. **Scope control:** This register is a record of known issues, not standing authorization to modify the codebase.

## 10. Current Assessment

The Phase 4 review identified no release blockers.

The 24 original audit findings were verified, with AUD-24 remaining partially verified due to the documented residual cases.

The current version can proceed through its planned release process without treating the deferred items in this register as mandatory pre-release work.

The 1.1.14 User Guide is delivered with its twelve instructional screenshots
and executed Cypress coverage (KI-11, KI-14 resolved on 2026-11-17). The only
User Guide related limitation left open is the shared-shell drawer issue
KI-15, which does not affect the guide's own behaviour.

The RTL desktop sidebar geometry is verified closed as of 2026-11-20: the
sidebar's menu-facing edge is measured against the fixed containing block the
browser actually uses (not `innerWidth`), stays sub-pixel aligned, and
re-anchors after a browser zoom step that crosses WordPress' auto-fold
breakpoint (§7). That record also explains why the Cypress suite reported the
sidebar flush before the correction: its Electron browser has no classic
scrollbar.

**Register status:** Accepted for tracking in future maintenance and release cycles.