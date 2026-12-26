# Changelog

All notable changes to the **Advanced Role Manager** plugin are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/) and this project adheres to
[Semantic Versioning](https://semver.org/) as far as practical for a WordPress plugin.

## [1.1.15] - 2026-12-11

Final verification pass, plus one defect fix. Apart from the
`Array to string conversion` fix under Fixed below, the plugin code is the same
as 1.1.14/1.1.6; the rest of the change is test coverage, the release archive
and the documentation.

**Note:** the archive in `publishPackages/v1.1.15/` was built before that fix
and no longer matches the sources. Rebuild it before publishing.

### Added

- Browser coverage for areas that had PHPUnit evidence only:
  `cypress/e2e/inspector/inspector.cy.js` (5 — real checks, role comparison,
  content-access check row, external URL refused),
  `cypress/e2e/simulator/simulator.cy.js` (5 — read-only contract,
  hypothetical rule, nothing stored),
  `cypress/e2e/rules/redirect-action.cy.js` (3 — real `302` with `Location`,
  administrator not redirected, capability-target redirect),
  `cypress/e2e/rules/message-action.cy.js` (2 — custom message shown on a real
  `403`, administrator keeps the item),
  `cypress/e2e/rules/media-library.cy.js` (2 — server-rendered Media Library
  list filtered for an author, complete for an administrator),
  `cypress/e2e/lifecycle/lifecycle.cy.js` (4 — assign, renew, cancel, sweep)
  and `cypress/e2e/lifecycle/expiry.cy.js` (1 — a real due time passes and the
  sweep removes the managed role).
- The full suite (`node cypress/run-e2e-with-proxy-bypass.js`) passed with 17
  specs and 102 tests before the two new Cycle 3 specs above were added.

### Fixed

- `ContentAccessService::filter_media_admin_query()` cast the `post_type` query
  variable to a string. `WP_Query` accepts a list (the Media Library modal
  sends `[ 'attachment' ]`), so PHP logged `Array to string conversion` and
  the attachment check compared against the word `Array`. The list is now
  normalised, and the attachment filter runs. Covered by two new tests in
  `tests/phpunit/ContentVisibilityTest.php`.
- Release packaging: `publish.ps1` staged only `src/`, `languages/` and three
  root files, so `assets/css/admin-notices.css` — enqueued by
  `AdminMenu::enqueue_assets()` — was missing from the ZIP, and the package's
own PHPUnit run reported four `NoticeLayoutContractTest` errors. The file is
  now in `publishPackages/v1.1.15/synergy-role-manager-1.1.15.zip` and the
  manifest hash was recomputed. `publish.ps1` itself is unchanged; its
  staging list still needs the owner's fix.

### Known, unchanged

- The license gate is still forced (`$rtlLicenseActive = true` in the entry
  file) and the license artifact is still not packaged, so activation is
  unverified. See `docs/HANDOFF.md`.

## [1.1.6] - 2026-12-09

Content-access expansion: one rule model now covers content as well as
capabilities, and the rule builder was rebuilt as a readable authoring
experience. No existing rule changes meaning.

### Added

- **Advanced content access control**: `arm_rules` gains `target_type`
  (`capability` | `post_type` | `post` | `taxonomy` | `media`),
  `target_value` and `action_config`, with the `redirect` and `message`
  actions on top of `allow`/`deny`. Enforcement is server-side for front-end
  requests (singular content, archives, search, feeds), REST single objects
  and collections, and the Media Library. Administrators, previews and
  wp-admin are exempt; `ARM_DISABLE_RULES` still disables everything.
- **New condition types** on the same flat condition model: `role`,
  `user_identity`, `login_state`, `content_type`, `content_item`,
  `taxonomy` (in addition to time, IP, ownership and user metadata).
- **Visual rule builder redesign**: numbered sections (what / who / when /
  what happens), readable rule summaries, reorderable conditions, an
  action-configuration area for redirect and message, deterministic priority
  editing, duplicate and enable/disable actions, search and target filters,
  and useful empty states. Existing test ids and stored rule semantics are
  preserved.
- **Permission Simulator** (`#/simulator`, `POST /simulator`): compares the
  current decision with a hypothetical one (roles, capabilities or a
  hypothetical rule). It is strictly read-only: no role, capability, rule or
  content record is written, and the response states the limitations.
- **Media Library access**: media targets and item rules hide restricted
  attachments from the AJAX grid and the admin list and refuse their REST
  reads. Direct file URLs are explicitly NOT protected; see
  `docs/CONTENT_ACCESS_CONTROL.md`.
- **Access Inspector integration**: a new "Content access rules" check
  reports the deciding content rule, its priority and its action, and says
  plainly when no content rule applies.

### Added

- **Item-level content visibility in listings.** A rule that names one post
  (`target_type` `post`, or `media` with an ID) now hides that item from every
  WordPress listing (blog index, category/tag/custom-taxonomy archives,
  search, post-type archives, feeds, REST collections) through one
  `posts_clauses` exclusion. Pagination and result counts follow the filter;
  administrators, editors who can edit the item, previews and wp-admin keep
  their view. REST read sub-routes (`/revisions`, `/autosaves`) of a
  restricted item are refused; REST write routes stay with WordPress'
  capability checks. The REST collection guard now maps a REST base
  (`posts`) to its post type (`post`).

### Fixed

- **An item-restricted post answered `404` on its own permalink instead of the
  rule's action.** The listing filter also ran on the singular main query, so
  the query came back empty and WordPress flagged a 404 before the front-end
  check could run. The filter now skips the singular main query; the item's
  permalink gets the configured `403` + message or `302` redirect, and the
  administrator still sees the page. Covered by two new PHPUnit tests and a
  new Cypress case on the real permalink.
- **Licensed screens were locked on a licensed site.** `wp_localize_script`
  casts scalars to strings, so the PHP `true` of `licenseActive` reached the
  browser as `"1"` and the fail-closed `=== true` reader treated the site as
  unlicensed (the Rule Builder, Audit and Attribution screens showed their
  lock notice while every REST call succeeded). `AdminMenu` now also publishes
  `ARM_CONFIG.license` as an object, whose boolean survives the serializer.
  Both server and reader stay fail-closed; a string `"1"` still never
  unlocks a screen.

### Changed

- `Database::DB_VERSION` is `1.1.6`.
- `POST /rules` and `PUT /rules/{id}` no longer require `capability_key` at
  the route level. The repository requires it only when the target is a
  capability, so a content rule can be created from the API without a fake
  capability.
- Rule responses now return `action_config` as a JSON object (`{}` when
  empty) instead of the stored string, the same way `conditions` is returned. The new columns are added by the existing
  verified `dbDelta` recovery pass; no data is migrated and no row is
  rewritten.
- `RuleEngine` treats `redirect` and `message` as restricting actions for
  capability rules.
- Cypress E2E transport timeouts raised for this local install (each request
  takes about 15 s here); no assertion was relaxed.

## [1.1.14] - 2026-10-24

### Added

- **User Guide page (`#/guide`)**: a new page in the React admin panel,
  reachable as the last entry of the existing sidebar navigation, that
  documents every page that already exists — Getting started, Dashboard,
  Permission Matrix, Roles, Source Attribution, Audit Log, Rule Builder and
  Settings. Each section gives the page's purpose, the controls it offers,
  step-by-step instructions for its common operations and a “Good to know”
  note for behaviour that surprises administrators (administrator-role
  protection, partial bulk saves, protected capabilities and
  `ARM_DISABLE_RULES`, the accepted attribution source labels, pagination
  sizes).
- **Table of contents with active-section highlighting**: a sticky contents
  panel beside the guide (replaced by a “jump to a section” dropdown below
  the `md` breakpoint) that scrolls to a section on click and highlights the
  section currently being read. The list stays scrollable when the guide is
  long, and a “Back to top” action is available in both layouts.
- **Twelve instructional screenshots**: every guide section shows the real
  screenshot of the page it documents (`assets/guide/*.png`, bundled into
  `dist/`), with locale-specific captions that double as alt text.
  `GuideScreenshot` resolves images from `assets/guide/` through a webpack
  context, so replacing an image needs no code change, and a missing file
  still renders a labelled placeholder naming the expected path.
  `assets/guide/README.md` lists the twelve files and what each one shows.
- **Cypress coverage for the new page**: `cypress/component/UserGuidePage.cy.js`
  (section order, controls/steps/notes, numbered contents in both locales,
  scroll spy, jump menu, real-image decoding contract) and
  `cypress/e2e/guide/user-guide.cy.js` (sidebar entry, deep link, contents
  navigation, bundled screenshots, back-to-top, small-screen jump menu,
  English/LTR and Persian/RTL switching, and that other admin pages still
  navigate normally).

### Fixed

- **Contents highlight lagged behind the clicked entry**: the scroll spy used a
  hard-coded reading line (140 px) that sat *above* where a section heading
  actually lands under the sticky app bar, so clicking an entry left the
  previous entry highlighted. The reading line is now measured from the bottom
  of the sticky app bar, and a contents click positions the heading exactly on
  that line, so the clicked entry is the highlighted entry.
- **“Back to top” stopped short of the top**: it aligned the first section's
  heading on the reading line, leaving the page scrolled past its own title.
  Both back-to-top actions (desktop panel and small-screen footer) now return
  to the very top of the page.

### Implementation decisions

- **Guide copy lives in the existing i18n locale files** (`guide.*` in both
  `fa` and `en`), not in a parallel content system: the page is bilingual by
  default, follows the panel language switch at runtime and stays under the
  existing key-parity contract of `TranslationContractsTest`.
- **Contents entries scroll programmatically instead of using `#anchor`
  links.** The panel is mounted inside a `HashRouter`; an `href="#section"`
  would be interpreted as a route and navigate away from the guide. Entries
  are buttons with `aria-current`, and the route hash is asserted to stay on
  `#/guide`.
- **Scroll-spy uses one passive, rAF-throttled scroll listener** rather than
  an `IntersectionObserver` band, so the final (often short) section is still
  highlighted when the page is scrolled to the bottom.
- **No scope expansion**: no new dependency, no API, database, capability or
  authorization change, no change to any existing page's behaviour, and no
  redesign — the page reuses `PageHeader`, the MUI theme and the established
  `data-testid` conventions.

### Acceptance criteria (this task)

1. All existing user-facing pages and features are covered by a section.
2. The guide is reachable from the main admin navigation and by deep link
   (`#/guide`) without touching any other navigation behaviour.
3. The contents list scrolls to the matching section and marks it active.
4. The active section is highlighted while scrolling, including at the end of
   the page.
5. Screenshots render from `assets/guide/` when present and show an
   identifiable placeholder (file path + caption) when absent.
6. Layout works at desktop and phone widths (sticky panel vs. jump menu, no
   horizontal overflow).
7. No regression on existing pages (production build and full PHPUnit suite
   stay green; the existing Cypress suites are unchanged).

### Verification

- `npm run build` — **exit 0** (production bundle, 3 known webpack
  performance warnings only).
- `npm run test:php` — **OK (507 tests, 3135 assertions)**, exit 0; the locale
  parity assertions cover the new `guide.*` keys.
- `npx cypress run --component --browser chrome` — **65 / 65 passing**,
  10 specs, exit 0; the guide component spec passes 12 / 12.
- `npm run test:e2e` (real WordPress admin at `http://projects.test`) —
  **49 / 49 passing**, 8 specs, exit 0; the guide E2E spec passes 9 / 9.
- Rendered in headless Chrome (1440×900 and 390×844) against a harness that
  mounts the real `App`: 8 sections, all twelve images decoded, “User Guide”
  present in the sidebar, contents clicks scrolling the section under the
  sticky bar while the hash stayed `#/guide`, the sidebar collapsing to the
  jump menu at 390 px, and Persian/RTL plus English/LTR rendering verified.
- A temporary probe image placed at `assets/guide/overview.png` replaced
  exactly that placeholder (12 → 11 placeholders) and was removed afterwards.
- No browser or test infrastructure was installed: the runs use the machine's
  existing Chrome.

The contents numbering in the English and Persian tables of contents is the
same (the number comes from the section order, not from the locale); the guide
QA replaced an earlier assertion that expected the wrong position.

### Limitations

- `cypress verify`'s Electron smoke test hangs in this environment, so both
  Cypress layers must be run with `--browser chrome` (or `--browser chrome`
  through `npm run test:e2e:chrome`). This is recorded in `KNOWN-ISSUES.md`
  KI-11.
- The shared admin drawer placed the language switch just below the fold at
  1440×900 (`KNOWN-ISSUES.md` KI-15). Superseded on 2026-11-19: the switch no
  longer exists (see the correction below), so there is no control to place.

### Corrected — RTL/LTR placement and WordPress language source (2026-11-19)

- **The plugin no longer has a language switch.** The Persian/English toggle
  in the top bar is removed, no selector replaced it, and the plugin-side
  language preference and its persistence are gone. WordPress' admin language
  (`get_user_locale()`) is the single source of truth for the panel's copy, and
  WordPress' `is_rtl()` for its direction; both arrive in `ARM_CONFIG` and are
  resolved in `assets/src/contexts/wpLocale.js`. All existing `fa` and `en`
  translations, and the translation infrastructure, are unchanged.
- **Direction is scoped to the plugin** (`#arm-root`), never `<html>`: the
  WordPress admin page keeps the layout WordPress rendered, so the panel can
  no longer flip the native menu and its own margins apart.
- **Desktop placement follows the real menu.** The shell measures the docked
  WordPress menu's rectangle, derives which physical side it occupies, and
  adds the clearance the shell needs, so the application occupies only the
  area the native menu leaves free — to its right in English/LTR, to its left
  in Persian/RTL. Previously the panel's own language decided the side, so an
  English panel on a Persian admin drew the shell (and its fixed sidebar)
  inside the area the menu occupies. The `#arm-root { direction: inherit }`
  rule that overrode the `dir` attribute is removed; sides are cancelled with
  physical insets, which no direction can swap.
- **The mobile drawer opens from the WordPress side** in both languages. Its
  paper is portaled to `<body>`, so it now carries the direction explicitly
  and is capped at `maxWidth: 100vw`; both drawer papers take their top and
  height from the measured admin-bar offset instead of
  `--wp-admin--admin-bar--height`, which stays 46 px after WordPress switches
  the bar to `position: absolute` and it scrolls away.
- **Fixed sidebar no longer lands one scrollbar inside the menu in RTL**: its
  right-hand inset was measured from `documentElement.clientWidth`, but a fixed
  element's right offset is resolved against the initial containing block whose
  right edge is the viewport edge — and RTL paints the scrollbar on the left, so
  the sidebar overlapped the native menu by exactly 15 px as soon as a page grew
  a scrollbar. The inset is now measured from `window.innerWidth`, which is also
  stable when a scrollbar appears.
- **Tests**: `cypress/e2e/layout/admin-shell.cy.js` now drives the language the
  way an administrator does — through the WordPress user locale, via a
  test-only Cypress task that writes the same user meta the profile screen
  writes — and asserts placement, drawer side, keyboard behaviour and the
  absence of any plugin language switch across 2 languages × 5 viewports ×
  3 scroll positions.

### Fixed — Responsive tables (2026-11-19)

- **Data tables stay usable on narrow viewports.** The Roles, Source
  Attribution (resolved and baseline), Audit Log and Rule Builder tables were
  rendered directly inside a `Paper` with no scroll container and no minimum
  width, so on a phone-width viewport their columns were squeezed and clipped,
  and unbreakable content (role/capability keys, IP addresses, dates) pushed
  the table past the `Paper` until the whole admin page scrolled sideways.
- **New shared wrapper `ResponsiveTable`** (`assets/src/components/common/`):
  the table keeps a per-page minimum width, the overflow scrolls *inside* the
  table's own container, touch scrolling works, the container is a
  keyboard-reachable named region, and RTL/LTR each scroll from their own start
  edge. Every column stays present and reachable at 1440×900, 768×1024,
  390×844 and 360×800 in both languages; no column is hidden to fit and no
  page-level horizontal overflow is introduced. The Permission Matrix's
  `DataGrid` (the reference behaviour) is unchanged.

### Fixed — Language-specific User Guide screenshots (2026-11-19)

- **The guide's twelve screenshots now come from the WordPress admin
  language's own folder**: `assets/guide/en/` for an English admin,
  `assets/guide/fa/` for a Persian one, same file names in both. The selection
  reads the locale WordPress resolved (`ARM_CONFIG.locale`), not a plugin
  preference — there is still no language switch and no stored language. Each
  language folder is an independent webpack source (see the RTL/alignment note
  below): there is no shared flat fallback and no fallback to the other
  language's folder, so a picture added to one folder can never satisfy the
  other language. Captions, alt text, sections, contents navigation and
  screenshot assignments are unchanged.
- **Asset note**: the `en/` and `fa/` files are currently byte-identical copies,
  so the two languages show the same picture until distinct captures are
  supplied; webpack deduplicates them, so the bundle emits 12 unique image
  assets rather than 24.

### Fixed — RTL sidebar alignment and mobile drawer direction (2026-11-19)

- **Persian (RTL) desktop: the sidebar now sits exactly on the native
  WordPress menu's edge.** The permanent sidebar is a viewport-fixed box, so
  its position came from a measured viewport inset that was rounded to whole
  CSS pixels. Any fractional admin layout edge (browser zoom other than 100%,
  DPR scaling, a fractional menu/content width) then left a sub-pixel gap or
  overlap along the whole height of the sidebar. The inset and the shell
  clearance it is derived from are now published with sub-pixel precision, so
  the sidebar edge and the native menu edge coincide; no negative margin or
  viewport-specific visual patch was used, and the English desktop layout is
  byte-for-byte unchanged.
- **Persian (RTL) mobile: the drawer opens from the RIGHT edge, not across the
  page.** MUI docks a horizontal drawer by its physical anchor, but derives the
  Slide transition direction from that anchor *after* flipping horizontal
  anchors for RTL. With the physical anchor `right` the paper was docked on the
  right while its transition was computed for `left`, so it started one
  viewport to the left and swept across the page - over the RTL scrollbar, which
  browsers paint on the left. The transition direction is now stated explicitly
  in the same physical terms as the anchor (identical to what MUI already
  computed in LTR), so the drawer enters from, and stays anchored to, the right
  edge and never covers the scrollbar. LTR behaviour is unchanged.
- **Guide screenshots: the two language folders are independent sources.**
  `assets/guide/en/` and `assets/guide/fa/` are now two separate webpack
  contexts with no shared or cross-language fallback; a figure whose file is
  missing for the active language renders the labelled placeholder naming the
  exact expected path instead of borrowing the other language's picture.
  Identical file contents today therefore do not consolidate the two sources.

### Fixed — RTL desktop sidebar gap and browser zoom stability (2026-11-20)

- **Persian (RTL) desktop: the sidebar no longer stands one scrollbar away
  from the native WordPress menu.** The permanent sidebar is a viewport-fixed
  box, so its menu-facing edge is placed by a measured inset, and that inset
  was arithmetic on `window.innerWidth`. A real browser paints its classic
  scrollbar on the LEFT of an RTL page, so the fixed containing block ends at
  `documentElement.clientWidth` - 15 CSS px short of `innerWidth` at 100 %, and
  `15 / zoom` at every other step - while the plugin's `#wpcontent` box is
  measured in the `clientWidth` space. The two spaces were mixed, which pushed
  the sidebar one scrollbar off the menu. A zero-height fixed probe rendered
  inside the shell now reports the edges the sidebar's `left:`/`right:` really
  resolve against, and the inset is derived from those, so no scrollbar
  arithmetic exists anywhere. (Cypress' Electron browser uses overlay
  scrollbars, which is why the suite previously reported the sidebar flush.)
- **Browser zoom no longer leaves the sidebar on a stale offset.** A zoom step
  that crosses WordPress' auto-fold breakpoint fires `resize` *before*
  WordPress folds the menu (160 px -> 36 px) and pulls `#wpcontent` in to
  match; no further event fires for that reflow, so the single measurement
  taken on `resize` recorded the pre-zoom chrome and the fixed sidebar kept its
  old inset (a measured 124 px gap at 150 % zoom that never corrected itself).
  The shell now re-measures over a settling window, whenever the admin chrome
  changes size (`ResizeObserver` on `#wpcontent`, `#wpbody-content`,
  `#adminmenuwrap`, `#arm-root`, `#wpadminbar`), on `visualViewport` resize and
  on a device-pixel-ratio change.
- **Sub-pixel edges are honoured (carried over from the previous correction)**:
  the inset and the shell clearance it is derived from are published with
  sub-pixel precision, so a fractional admin layout cannot leave a hairline
  seam or overlap along the sidebar's height.
- **New tests**: `cypress/component/AppLayout.cy.js` asserts that moving the
  probe's edge moves the inset (and that `innerWidth` is not consulted) and
  that a 160.4 px admin layout keeps a fractional inset;
  `cypress/e2e/layout/admin-shell.cy.js` asserts the sidebar's edge against
  WordPress' own menu box to 0.05 px and adds, in both languages, a test that
  folds the menu after the page has settled and requires the sidebar to
  re-anchor. Measured in Chrome at 67 %, 80 %, 100 %, 125 % and 150 % zoom the
  sidebar-to-menu distance is 0.000-0.023 px, converging within ~290 ms.

### Fixed — mobile drawer belongs to the plugin application (2026-11-20)

- **Persian (RTL) mobile: the drawer opens below the plugin's own top bar and
  inside the plugin shell, not against the browser viewport.** It is portaled
  to `<body>`, so it was positioned with `top: <admin bar height>` - the bottom
  of the *native* admin bar, which is exactly where the plugin's top bar
  starts, so the drawer replaced the application's toolbar while open - and
  with its anchor on the viewport edge. With a classic scrollbar the layout
  viewport is 15 CSS px narrower than `window.innerWidth`, so the drawer's
  right edge landed on the strip the scrollbar occupies. Its top now comes
  from the measured bottom edge of the plugin top bar
  (`--arm-appbar-bottom`) and its side from the same measured shell inset the
  desktop sidebar uses; MUI's modal root spans the layout viewport and clips
  the paper to it. English (LTR) keeps its left-side drawer and its entry
  direction; only the boundary it is measured against changed.
- **The opening animation starts at the shell's edge and never paints over
  the scrollbar.** Slide translates the paper a full drawer width outwards
  before it slides in, so the entry frames used to cover the scrollbar strip.
  The modal root now clips its content (`contain: paint`), and a hit test with
  the paper forced a full width past the boundary confirms the strip is never
  painted or intercepted by the drawer.
- **The drawer boundary test no longer assumes the scrollbar's side.** The E2E
  assertion compared the modal root's right edge with
  `documentElement.clientWidth`, a width, so it only held when the classic
  scrollbar sat on the trailing edge; Cypress' Electron browser paints the RTL
  scrollbar on the leading edge, which failed the suite with `expected 390 to
  be at most 375.05` even though the drawer, backdrop and paper were all
  correctly contained. The test now derives the viewport's edges from the
  document element, locates the scrollbar strip on whichever side is left
  uncovered, and asserts that no drawer layer reaches into it and that a hit
  test there never lands inside the drawer. No application code changed - see
  KNOWN-ISSUES §8.5.
- **The page keeps its own scrollbar while the drawer is open.** The drawer no
  longer uses MUI's scroll lock (which hides the classic scrollbar and
  compensates with 15 px of body padding - moving the layout viewport out from
  under the drawer). Modality is unchanged: the backdrop still blocks the
  panel, Escape and backdrop clicks still close the drawer, and navigation
  closes it as before. The backdrop now dims the plugin application (from the
  top bar's bottom edge) instead of WordPress' chrome.
- **New tests**: `cypress/component/AppLayout.cy.js` asserts the drawer
  against the plugin top bar (including a real 32 px admin bar above it, to
  prove the drawer follows the plugin bar and not the admin bar), the clip and
  the scoped backdrop; `cypress/e2e/layout/admin-shell.cy.js` asserts the same
  in the real WordPress admin for both languages, and asserts the direction of
  travel of the opening frames against the shell boundary.

### Changed

- **Version headers**: plugin header, `readme.txt` stable tag and changelog
  aligned on 1.1.14.

## [1.1.13] - 2026-10-20

### Changed

- **Manual-only origin display (Role Origins + Permission Matrix)**: the
  origin chip no longer shows automatic labels as if they were provenance.
  When an administrator registered an origin through the manual override
  mechanism, the exact registered label is shown; every other row renders
  the localized **“Not registered” / «ثبت نشده»** label instead of the
  previous ambiguous “Unknown”. The decision is server-derived
  (`origin_is_manual`, `origin_registered_label` — additive, read-only
  fields on the attribution read); evidence layers, confidence and the
  manual override workflow/validation are unchanged, no stored attribution
  or ownership data is rewritten, and the display change never affects
  authorization or role–capability behavior.
- **Legacy Core display (Baseline panel)**: the baseline “core” chip no
  longer renders the stored snapshot flag as-is. Rows the administrator
  never manually corrected are labelled from the trusted canonical
  classification (`canonical_is_core`, derived read-only from
  `is_canonical_core_item()`): canonical+flagged → “Core”,
  flagged-but-non-canonical (the pre-v1.1.6 legacy snapshot pattern) →
  **“Core (legacy flag)”**, canonical-but-unflagged → “Core (flag not
  recorded)”, otherwise → “Non-core”. Manual corrections keep displaying
  the admin’s own assertion. The stored `is_core` values are never
  rewritten (no data migration in this release), the canonical gate that
  feeds origin classification is untouched, and a stale baseline flag
  still cannot create a `source_type = core` attribution.

### Tests

- New `OriginDisplayContractTest` locks: registered-origin display data,
  non-manual rows staying non-manual (inferred/weak evidence included),
  manual-override survival through reconciliation, legacy `is_core = 1`
  being unable to produce a core attribution, canonical core still
  classifying correctly, no silent baseline rewrites on read, role/capability
  identity separation unaffected, and derived fields being additive to the
  raw row contract.
- `TranslationContractsTest` extends to v1.1.13 declarations, the exact
  “Not registered” copy in both locales, and the manual-only display rules
  in the shared components.

### Unchanged by design

- No automatic origin scanning, static source analysis or runtime tracing
  was introduced. Historical legacy `is_core = 1` rows remain in storage —
  correcting production data still requires a separately authorized
  migration with a dry-run preview.

## [1.1.12] - 2026-10-20

### Added

- **Immediate origin attribution for ARM-created roles (H3)**:
  `RolesController::create_role()` now writes the matching Role Origins row
  at the creation site (`AttributionResolver::record_arm_created_role()`),
  labeled `plugin:synergy-role-manager` with layer-2 / high-confidence
  semantics. Previously BacktraceTracker deliberately skipped this plugin's
  own mutations, so an ARM-created role showed indefinite "Unknown" on the
  Role Origins page until the next scheduled reconciliation filled it as
  unknown/low. Ownership semantics are unchanged — the trusted registry
  remains the only ownership evidence; a failed attribution write is
  logged and does not fail role creation.
- Behavior locks as regression contracts (new suites): role creation
  attribution (`RoleCreateAttributionContractTest`), additive Origins
  coverage (`AttributionCoverageContractTest`), legacy-baseline manual
  correction (`LegacyBaselineOverrideContractTest`), and the
  discovery-vs-attribution independence contract
  (`RoleDiscoveryContractTest`).

### Fixed

- **Role Origins incomplete when the attribution table is partially
  populated (H5)**: `list_attribution` now performs an additive-only
  coverage fill (`AttributionResolver::ensure_coverage()`) for identities
  registered after the last reconciliation pass. Existing rows — manual
  overrides and layer-1/2 evidence included — are never touched, nothing
  is deleted on a read, evidence is never manufactured (the same canonical
  -set x baseline cross-join verdict as reconciliation), and a failed fill
  is logged while the response still serves the current rows. Idempotent:
  repeated reads fill nothing.
- **Override dialog discloses the source-label rule (H4)**: both the
  baseline override dialog and the add-entry dialog now show, before
  submission, that a non-core classification requires a recognized source
  label (localized, RTL-safe), with the inline error state hinting while
  the field is empty for a non-core selection. Server-side validation is
  unchanged and remains authoritative.

### Notes

- Legacy-shaped baseline rows (pre-1.1.6 records with `is_core = 1` stamped
  on non-canonical items) are NOT auto-migrated, per the no-historical
  -rewrite policy. They can be corrected individually through the existing
  manual override workflow (now contract-tested); whether such rows exist
  on a specific site must be verified against that site's database.

## [1.1.11] - 2026-10-19

### Added

- Backend contract regression tests for the fixes below, each exercising the
  actual failure conditions (not only happy paths): REST authorization/route
  wiring (`RestAuthorizationContractTest`), audit REST + annotation contracts
  (`AuditRestEndpointsContractTest`), role-update ordering and the reworked
  administrator self-lockout guard (`RolesUpdateContractTest`), snapshot
  persistence and diagnosis (`SnapshotManagerTest`), plus case additions to
  the rule-engine, rule ordering, matrix, attribution, baseline-activation
  and audit-entries suites.
- UI/REST contract surface: audit entries are annotated server-side with
  `rollbackable`; matrix bulk responses name skipped rows (`skipped_items`);
  role/matrix mutation responses distinguish `audit_logged: false` with an
  explicit `audit_warning`.

### Fixed

- **Rule conditions on absent user metadata (DATA-012)**: an ABSENT meta key
  is no longer conflated with a stored empty value. `get_user_meta()` returns
  `''` for both, so a rule like "user_meta contains ''" matched every user
  who had simply never set the key and silently denied the capability.
  Absent keys now fail closed (equals/contains false, not_equals true in the
  strict sense); a deliberately stored empty string keeps the old
  comparison behavior.
- **IP condition normalization (DATA-002)**: proxy-header inputs are validated
  (CIDR bounds, strict `X-Forwarded-For` parsing) and malformed proxy data is
  logged exactly once per request instead of being silently trusted.
- **Rollback marking integrity (DATA-004)**: `mark_rolled_back` is now a
  conditional compare-and-set; a lost race or failed write leaves the entry
  retryable instead of claiming the rollback, and create-role restore is
  idempotent for ARM-owned released roles while still refusing ghost rows.
- **Audit read determinism and 3-state status (DATA-009/010)**: same-second
  audit reads tie-break by id DESC; a storage failure is a `null` (reported
  as REST 503-class storage error, never an empty list), and
  `get_entry_status()` distinguishes found / not found / storage failure at
  the REST boundary (400/404/500 correctly separated).
- **Rollbackability annotation (DATA-005)**: the Auditor REST response marks
  whether each entry is really rollbackable; the Audit page hides the
  rollback control for entries the server declares non-rollbackable.
- **Baseline-override honesty (DATA-006)**: the attribution projection write
  is checked — a failed update or an insert that does not provably land
  makes the override endpoint return failure (500) instead of reporting
  success. Retry is idempotent.
- **Baseline capture completeness (DATA-007)**: the captured flag is set only
  when the baseline is provably complete on the read side; re-captures are
  de-duplicated by identity, a partial activation leaves the flag unset so
  the next activation completes the missing rows, and the recovery path
  verifies completeness the same way.
- **Snapshot persistence (DATA-008)**: snapshot insert results are checked
  and failures logged with a diagnosable message; a missing pending
  "before" state is diagnosed, not silently swallowed.
- **Rule priority semantics (DATA-013)**: rule evaluation orders by
  priority (then id) instead of unordered reads, and updates that omit a
  priority preserve the stored value instead of resetting it to 10.
- **Rule deletion contract (DATA-014)**: delete distinguishes a failed write
  (storage error) from an unknown rule and reports the correct REST status,
  never a fictitious 200 success.
- **`is_rolled_back` filter validation (DATA-015)**: the audit filter
  validates 0/1 at the REST boundary (400 on garbage instead of ignoring it).
- **Ownership + audit-trail honesty (OWN-001/OWN-004/OWN-005)**: role updates
  validate the ENTIRE input before any write (a rejected rename/capability
  mix leaves no partial, unaudited change); failed roles-option writes are
  500s, not fake successes; failed audit writes surface
  `audit_logged:false` + an explicit warning in the response; and the
  administrator self-lockout guard now also refuses the ID-based
  revocation bypass (an explicit `false` revokes a capability just like
  omitting the key).
- **Rule-route charset consistency (REL-018, reconciliation)**: verified the
  rule-route parameter regex is consistent by design with the create-path
  identifier charset (dot-free contains-what-it-matches keys) and pinned
  both as test evidence; no defect existed to fix here.
- **Matrix accounting**: malformed rows are counted exactly once and named
  in `skipped_items` (a mid-release regression double-counted malformed
  rows when named-row reporting was added).

### Changed (UI/i18n)

- **Matrix page (UI-001/UI-004)**: a failed fetch renders the shared error
  state with retry instead of a silently empty grid; named skipped rows are
  surfaced after a mixed save.
- **Dashboard (UI-003)**: all sources failing renders the error state with a
  combined retry; partial failures show an explicit warning banner instead
  of quietly reading as zeros.
- **Audit page (UI-002/UI-006)**: the rollback confirmation cannot be
  re-triggered while its request is in flight; icon-only buttons gained
  accessible labels (also Rules, Roles, condition removal, and the mobile
  menu toggle).
- **Client fallback (I18N-001)**: the transport-error fallback is now an
  i18n key (the English UI no longer falls back to a hardcoded Persian
  sentence).
- **Plural forms (I18N-002)**: `matrix.pendingChanges` uses i18next
  `_one/_other` plural forms so English reads "1 unsaved change".

## [1.1.10] - 2026-10-19

### Added

- Regression tests for the three fixes below:
  `tests/phpunit/RuleEngineStorageFailureTest.php` (5 cases) and
  `tests/phpunit/RollbackIntegrityTest.php` (12 cases), each covering the
  failure paths - not only the happy paths.

### Fixed

- **Rule engine (audit finding DATA-001)**: a failed rules-table read
  (`wpdb` returning `null`) is no longer conflated with a successful
  zero-row read. A failed read now (a) writes exactly one diagnosable PHP
  error-log record for the degraded request (same channel and format as
  `RuleRepository::get_all()`, no sensitive data), (b) leaves the caps
  unchanged rather than pretending to have evaluated rules, and (c) is
  reset by `invalidate_rules_cache()` so fresh rules are read as soon as
  storage recovers - a failed read can never again silently disable every
  restriction for a request.
- **Rollback ownership (audit finding OWN-002)**: delete-role rollback
  registers ownership only after verifying that `add_role()` actually
  created the role (a non-null result). A refused creation (`null`, e.g. a
  racing foreign writer recreated the role key) fails closed: no ownership
  is claimed for a role ARM did not create, the foreign role is left
  untouched, and the released-ownership history stays intact.
- **Rollback honesty (audit finding DATA-003)**: rollback outcomes are now
  explicit at every branch. Delete-role rollback fails instead of
  overwriting a pre-existing role; rename rollback fails when the captured
  previous name is missing, the target role is gone, or the roles-option
  write fails; create-role rollback verifies the removal took effect
  (an already-absent role is documented idempotent success); and bulk
  matrix rollback reports skipped roles (`partial=true`, skipped keys and
  names in the message) instead of blanket success. `is_rolled_back=1` is
  written only for complete restorations - incomplete ones stay unmarked
  and retryable.

## [1.1.9] - 2026-10-19

### Changed

- **Dashboard redesign**: the summary cards (roles, capabilities, audit
  entries, active rules) were rebuilt with icon chips, prominent numeric
  values, and descriptive captions under each stat. Unchanged metrics and
  the same REST data sources; the audit card now reports the paginated
  total instead of the 5-entry preview length.
- **New "Role distribution" visualization**: horizontal bars of the users
  currently assigned to each role, rendered from the existing
  `RolesController::list_roles` `user_count` values (no additional requests,
  no chart library, accessible per-bar labels and a textual summary, with
  an explicit empty state when no role has any users).
- **New "Recent activity" section**: shows the five most recent audit
  entries already fetched for the stat, reusing the shared
  `audit.actions.*` labels and the same UTC date formatting as the audit
  page, plus a link to the audit log.
- **New "Quick actions" card**: buttons navigating to the existing
  management screens (Permission Matrix, Roles, Rule Builder, Source
  Attribution, Audit Log, Settings) via the app's existing SPA routes.

## [1.1.8] - 2026-10-18

### Fixed

- **Matrix bulk-save result messages**: `matrix.partialSave` and
  `matrix.nothingApplied` now use i18next interpolation (`{{applied}}`,
  `{{refused}}`, `{{skipped}}`), so the UI shows the real operation counts
  instead of the literal `{applied}` / `{refused}` / `{skipped}` placeholder
  text that leaked through in both the Persian and English interfaces.
- **Missing rule-form message**: added `rules.conditionErrors.metaKeyRequired`
  to both locales. An empty user-metadata key in a rule condition now shows a
  proper field-adjacent message instead of the raw internal translation key.
- **Missing audit action labels**: added `audit.actions.update_role_caps`,
  `audit.actions.delete_rule`, and `audit.actions.reconcile_item_removed`.
  Audit log rows for these events previously displayed the raw internal
  action codes to the administrator.
- **Missing attribution label**: `manual_override` rows in the Source
  Attribution table now display "اصلاح دستی مدیر" / "Manual override"
  instead of the raw resolver token.

### Changed

- The admin-menu label now uses the same translatable Persian string as the
  page title, unifying the plugin's Persian-default navigation (the
  hardcoded English "Roles Management" label was removed).
- `languages/synergy-role-manager.pot` was regenerated against the updated
  PHP source (61 msgids / 79 call sites; the `Roles Management` msgid was
  merged away) with `Project-Id-Version: Advanced Role Manager 1.1.8`.

### Tests

- New `tests/phpunit/TranslationContractsTest.php` (10 tests / 433
  assertions) locks in the translation contracts: FA/EN key parity, i18next
  `{{...}}` interpolation grammar (no single-brace tokens), presence of all
  keys added in this release, consumer-side wiring in the UI sources, and
  consistency of the authoritative version declarations.
- Full suite: **294 tests / 1651 assertions, all green**.

## [1.1.7] - 2026-10-18

### Security — trusted ownership registry and fail-closed write gates

- A persistent ownership registry (`arm_owned_roles`) records exactly the
  roles this plugin creates, at creation time; ownership is never inferred
  from baseline rows, `is_core` flags, display names, labels, or naming
  patterns; corrupted or unknown registry state fails closed.
- Every role/capability write path the plugin exposes (create, rename,
  capability replacement, matrix edits, delete, rollback) now requires
  proven ownership and refuses unowned roles server-side
  (HTTP 403 `arm_not_role_owner`).
- Administrator-role protections are extended to every rollback path
  (capability restore, role re-creation, state replay).

### Fixed

- **Role creation hardening**: the raw role key is validated against the
  identifier contract instead of being silently rewritten; `add_role()`'s
  return value is treated as the creation proof (semantics verified against
  WordPress 5.8–7.1.3 source), so a pre-existing or concurrently created
  role is never adopted, ownership is registered only after the role verifiably
  exists, and a registry-persistence failure rolls the just-created role
  back with a 500 `arm_role_registration_failed` response; a role that
  already exists answers 409 `arm_role_exists` without ownership writes or
  audit events; the `create_role` audit event is recorded only on complete
  success.
- **Scheduled lifecycle containment**: the post-upgrade reconciliation, the
  daily reconciliation (via a new dedicated cron callback) and the retention
  cleanup catch exceptions at their cron boundaries, write one diagnostic
  log line and never report success; retry is delegated to the next
  scheduled run (documented limitation — no retry machinery was added);
  synchronous exception propagation from `reconcile_all()` for internal
  callers is preserved.
- **Evidence-first removal**: when a tracked role/capability disappears
  from WordPress state, the removal audit event is written before the
  attribution row is deleted; a failed audit insert preserves the row for
  retry; removal deduplication is scoped to the row instance, so a
  re-created item that disappears again produces its own removal event
  while retries of the same row never duplicate events.
- Healthy-path schema verification now probes required table columns in
  addition to table existence; recovery remains additive-only via `dbDelta`.
- The attribution matrix empty-state payload is consistently shaped for the
  frontend (crash path removed); the rules list tolerates storage failure;
  the audit page renders an error state with a retry affordance instead of
  a blank screen.
- **Manual provenance completion**: the "add baseline entry" workflow is
  wired end-to-end; free-text source labels are validated and rejected
  (HTTP 400) rather than silently rewritten into a stable identity; rows
  whose only evidence is an unresolved backtrace caller no longer claim
  `unknown/high` confidence — they resolve to an honest null.
- The core canonical role/capability template was aligned with the
  WordPress core role-creation chain of the verified WordPress version
  (`unfiltered_upload` restored for the administrator role; the stale
  `assign_categories` grant removed).
- Uninstall hygiene: the ownership registry and schema-error options are
  removed in both the single-site and multisite uninstall branches; roles
  and capabilities remain untouched.

### Added

- `languages/synergy-role-manager.pot` — translation template covering the
  PHP text domain (Persian msgids, the product's default language; the
  React interface ships its own bundled `fa`/`en` resources and is not part
  of the WordPress translation pipeline). Persian remains the default
  language of this release; the English resource is preserved.

### Tests

- Full PHPUnit suite: **284 tests, 1218 assertions — green** (hermetic
  in-memory doubles; no shared-site or database interaction).

## [1.1.6] - 2026-10-18

### Fixed — Attribution accuracy: baseline membership no longer claims "WordPress Core" provenance

After deploying v1.1.5, the attribution matrix showed virtually all roles
as `WordPress Core / Medium` — including third-party ones. Root cause
(verified in source): the v1.1.5 baseline self-heal captured the baseline
on an ESTABLISHED site (plugins had already registered their roles), and
`reconcile_all()` treated **baseline membership** as evidence that
WordPress core created the item — conflating three distinct concepts:

1. **Current role state** — the role exists in `wp_roles()` now (no
   creator information in the registry; the API never records who
   registered a role).
2. **Baseline presence** — the item existed at capture time (a state
   snapshot, by design: `capture_initial_baseline()` marks everything
   present as part of the recorded state).
3. **Creation provenance** — who actually registered the role (what this
   feature must answer).

A baseline cannot answer 3 from data about 2. The corrected rule
(`AttributionResolver::layer3_evidence()`): a role/capability is
classified `core` / `medium` **only** when BOTH

- the item is in the canonical WordPress-core sets (the five default
  roles, plus each role's fixed default capability template — the only
  reliable core footprint in the WordPress registry), **and**
- the relevant baseline entries exist (the item predates the baseline,
  consistent with core-supplied state).

Suggestive role names prove nothing; plugin ownership is never guessed
from names; everything else stays honestly `unknown` / `low`.

#### Corrections and protections

- **v1.1.5-era wrong claims are corrected**: rows whose ONLY evidence is
  the Layer-3 pass (no manual override, no Layer 1/2 record) and whose
  stored claim deviates from the cross-joined evidence (e.g. a
  third-party role classified `core` from baseline-only semantics) are
  deterministically rewritten to the evidence state, with the row id and
  identity preserved and a diagnostic noting the exact re-classification.
  Rows carrying Manual-override or Layer 1/2 evidence are irrevocably
  protected from this path.
- **Ranking kept**: knowledge-free rows (`unknown`) upgrade through the
  ordinary, ranking-aware upsert; nothing valid is downgraded by weaker
  evidence; a prior `core` classification is not merely "preserved" when
  its only basis was the discarded state/provenance conflation.
- **Idempotence**: equal evidence ⇒ no write at all; repeated passes are
  byte-identical on the stored rows.
- **Documented limitation**: for roles predating tracking and outside
  the canonical sets, the original creator cannot be recovered from the
  data WordPress stores — the manual override panel is the place to
  record actually known provenance; the plugin deliberately reports
  `unknown` instead of asserting an unprovable `core` origin.

#### Tests

Twelve new PHPUnit tests (`AttributionEvidenceTest`): canonical core
role/pair classification; no core from baseline presence alone; Layer-2
provenance survival; unproven roles stay unknown (incl. post-baseline
roles); canonical-name-without-baseline is insufficient; upgrades use
cross-joined evidence; unsupported Layer-3 core claims corrected while
Layer-1 records are untouchable; manual overrides survive; baseline
capture manufactures no provenance; idempotent repeated passes; REST
values match backend evaluation; capability (cap, role) pairs follow the
same rule. Full suite: **165 tests / 560 assertions — green**.

No schema change required; `arm_db_version` (1.1.2) unchanged.

## [1.1.5] - 2026-10-18

### Fixed — Core Baseline "missing" and every role resolved as unknown / low confidence

On the live site the manual baseline panel reported the core baseline as
absent and every role resolved to an "unknown" source with "low"
confidence. Root cause (verified in source, one data-state chain):

1. `arm_baseline_captured` was set on the first (pre-1.1.3) activation —
   which ran BEFORE guarded schema verification existed, so the capture
   could land nowhere while the flag claimed success.
2. Because the flag blocks every later capture, no activation re-captured,
   and verified schema recovery repairs tables only — leaving
   `wp_arm_core_baseline` permanently empty behind a "captured" flag.
3. Reconciliation seeds attribution strictly from Layer-3 baseline
   evidence: with an empty baseline every role/capability was seeded
   `unknown`/`low` — and reconciliation skipped existing rows, so those
   knowledge-free results were frozen forever, even across daily crons
   and manual rebuilds. The manual editing page honestly reported the
   empty baseline (UI behavior correct; the defect was data state).

#### Fixes (two isolated changes)

- **Baseline self-heal** (`CoreBaselineReference::maybe_recover_baseline()`):
  fires ONLY when the stale flag exists AND the baseline table exists AND
  is completely empty AND roles are registered; uses the canonical capture
  service and its documented semantics; never overwrites or extends an
  existing (even partial) baseline; the flag is refreshed ONLY after rows
  are verified to have landed; zero-row outcomes leave the state
  diagnosable instead of "successful". Invoked from verified recovery
  passes and the explicit admin reconcile action only — never an extra
  capture probe on ordinary page loads.
- **Sticky-row re-evaluation** (`AttributionResolver::reconcile_all()`):
  rows previously seeded from an empty baseline (`source_type = 'unknown'`,
  `layer3_baseline`, no manual override) are re-evaluated against the
  CURRENT baseline through the ordinary upsert path — evidence-based
  upgrades to `core`/`medium`; genuinely-unknown items stay honestly
  unknown (`medium` never downgrades, manual overrides and Layer 1/2 rows
  are never touched, nothing is fabricated).
- **Robustness**: `upsert_attribution` no longer emits an undefined-key
  notice when a minimal/legacy row lacks the override-flag column value.

#### Tests

Six new PHPUnit tests (`BaselineRecoveryTest`): stale-flag + empty-baseline
self-heal with drifted `arm_db_version` (incl. idempotence), an existing
baseline never being overwritten, sticky-row re-evaluation with honest
unknown retention, override/Layer-2 protection, flag honesty on a zero-row
capture outcome, and per-item diagnosability of partial capture failures.
Full suite counts are reported in the validation run.

No database schema change was required, so `arm_db_version` (schema
1.1.2) is unchanged; recovery remains probe-driven.

## [1.1.4] - 2026-10-18

### Fixed — Composite index creation failed with "Specified key was too long; max key length is 1000 bytes"

The live MySQL engine enforces a **1000-byte composite-index limit** with
`utf8mb4` (4 bytes per character). The previous schema keys cost
`(20 + 191 + 191) × 4 = 1608 bytes`, so `dbDelta()` could never create
`wp_arm_core_baseline` (`KEY item_lookup (item_type, item_key, role_key)`) or
`wp_arm_source_attribution` (`UNIQUE KEY item_unique (item_type, item_key, role_key)`),
no matter how many times the v1.1.3 recovery reran it.

#### New index design (schema version 1.1.1)

- **Non-unique lookup keys shrink to prefix form inside an 880-byte budget:**
  `item_type(20) + item_key(150) + role_key(50) = 220 chars × 4 = 880 bytes`.
  Stored columns stay `VARCHAR(191)` — **all full values continue to be
  stored and compared in full**; the prefixes only prune candidate rows
  (exact WHERE-equality is evaluated against the whole columns, so shorter
  index prefixes can never change query results — only trim the engine's
  candidate scan).
- **Uniqueness replaced by a lossless deterministic hash:**
  new `item_hash CHAR(32)` column (`Database::item_hash()` — MD5 hex of
  `item_type | item_key | role_key` with an explicit sentinel for `NULL`
  role keys). At 128 bytes it fits far inside the 1000-byte limit and holds
  the **full original identity**, so no information is discarded. The
  engine `UNIQUE KEY item_identity (item_hash)` therefore enforces
  exactly the same row-uniqueness guarantee as before — not a lossy
  prefix-uniqueness approximation. Hash collisions do not affect lookup
  correctness because the resolver verifies full values
  (`item_type + item_key + role_key`) after locating a candidate row by
  hash. `NULL role_key` handling is intentionally TIGHTENED: the old
  engine `UNIQUE` treated `NULL` values as distinct, so two otherwise
  identical `role_key = NULL` rows were technically tolerated by the
  engine — a state the resolver's upsert path never produced, and one
  that would make any single-row hash lookup ambiguous. Under the hash
  design two rows with the same `(item_type, item_key, NULL)` identity
  compute the same `item_hash`, so the engine accepts exactly ONE
  canonical row per full identity (returned by the resolver's upsert
  convergence and covered by regression tests).
- **Rejected inserts are never silent (final-review hardening):** the
  writes into `arm_source_attribution` go through
  `insert_attribution_row()`, which checks the wpdb result. If the engine
  rejects the write (hash collision, duplicate, or transient failure),
  the row is re-located by FULL stored values — never by hash — and
  either self-healed in place (payload overlay + stale-hash repair on the
  existing row id) or reported to the PHP error log with the exact
  identity and hash. A rejected write can no longer silently disappear,
  and a hash collision can never attach one item's attribution to another
  item's row.
- **Fixed a wpdb format misalignment introduced with the `item_hash`
  payload append** (`force_override_attribution`): the insert's format
  list had 9 entries for 10 data keys; wpdb consumes format lists
  positionally (`wpdb::process_field_formats()` does `array_shift()`), so
  `item_key` was formatted with `%d` — a real engine would have stored
  the integer cast of the item key, silently corrupting the identity row.
  The list is now aligned 1:1 with the row keys, and the test double
  enforces the count match so future misalignments fail loudly.
- **Full-value correctness retained:** queries continue to reference
  `item_type`, `item_key` and `role_key` directly; `item_hash` only
  participates in the uniqueness constraint and in the stitching of hash
  lookups back to their original rows.

#### Non-destructive migration for existing installs

`ensure_schema()` now, in order, and idempotently:

1. Adds the `item_hash CHAR(32) NOT NULL` column via `ALTER TABLE` if it is
   missing.
2. Backfills every existing row's `item_hash` from the very values already
   stored in that row (`item_type | item_key | role_key`) — no data is
   rewritten, only the new column is computed.
3. Adds the `UNIQUE KEY item_identity (item_hash)` index **only after** the
   backfill has made every row's hash non-zero, and only if the index does
   not already exist.

Nothing is dropped, truncated, or recreated; an install whose tables were
already recreated is migrated in place.

#### Post-implementation live-incident fix (schema version 1.1.2)

A live v1.1.4-era site exposed a second defect in the shipped schema: the
CREATE TABLE statement for `wp_arm_source_attribution` had accidentally
dropped the `source_type` column in the 1.1.1 DDL rewrite, while
`REQUIRED_COLUMNS` and every resolver write (upsert / seed / manual
override) still required it and the matrix/REST output still read it —
resulting in the reported recovery failure
`missing_columns:source_attribution:source_type` with an empty
`mysql_error` (dbDelta succeeded; only the post-verification caught the
DDL/verifier drift).

- The column is declared again in the DDL (`source_type VARCHAR(20)
  NOT NULL`, matching the pre-1.1.4 historical definition); dbDelta adds
  it on existing tables, so the fix is additive and idempotent and no
  existing column, value, or row is touched.
- The live `arm_db_version` drift (`1.2.0`, never written by any code in
  this repo) is proven inert: `maybe_upgrade()` compares with strict
  `!==` and the actual gate is the physical SHOW TABLES/SHOW COLUMNS
  probe, so any drifted value fires exactly one verified repair, after
  which the option is written as the current code constant. The version
  is never changed merely to make verification pass.
- Two new regression tests: a DDL/REQUIRED_COLUMNS lock-step guard that
  parses the executed CREATE statements (this failure class is
  impossible to reintroduce silently), and the exact live-scenario
  recovery (table with `item_hash` but no `source_type`, stored version
  `1.2.0`, one surviving row, version advanced to the code constant only
  after verification).

#### Tests

Nine new PHPUnit tests (`SchemaIndexLimitTest`), plus four final-review
regression tests in the same file:

- The legacy wide keys demonstrably exceed the 1000-byte engine limit and
  fail on the modeled engine (reproducing the exact live error).
- Every key/`UNIQUE KEY` in every current schema statement costs ≤ 1000
  bytes on `utf8mb4` — the budget is asserted per statement, not per table.
- The two originally-failing tables create successfully on the modeled
  1000-byte-capped engine.
- Engine-level uniqueness is enforced (duplicate `item_hash` rows
  rejected).
- `NULL `role_key`` rows and role-keyed rows coexist under one unique
  index without violating either guarantee.
- Hash collision between two distinct identities does not produce a wrong
  attribution: full-value verification after the hash lookup intercepts
  the mismatch.
- A legacy wide-schema install migrates forward without losing rows.
- `arm_db_version` does **not** advance if the repaired state fails
  verification (fail-loudly, retry-capable, per v1.1.3 semantics).
- Force-override insert formats are positionally aligned with the row
  keys (`item_key` is `%s`, `is_manually_overridden` is `%d`) — the
  misalignment that would have integer-cast `item_key` on real engines.
- Two identical `role_key = NULL` identities converge on one canonical
  row through the resolver path (one insert, one id-based update) with
  the legacy distinct-NULL engine behavior traced in the test docblock.
- A rejected attribution write (modeled hash collision) is logged with
  the full identity + hash and neither stored nor misattributed.
- A rejected insert over a stale/empty-hash row of the same identity is
  self-healed in place (payload overlay + hash repair, no duplicate).

Full PHPUnit suite: **145 tests / 419 assertions — green** (132
pre-existing + 13 new).

## [1.1.3] - 2026-10-17
