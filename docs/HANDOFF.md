# Handoff — after the v1.1.6 content-access expansion

Date: 2026-12-09.

## What was done in this pass

See `docs/CHANGELOG.md` (section 1.1.6) and `docs/CONTENT_ACCESS_CONTROL.md`.

Code touched:

- `src/Access/ContentAccessEvaluator.php` (new) — the single decision point.
- `src/Access/ContentAccessService.php` (new) — front-end, REST and Media
  Library enforcement.
- `src/Access/PermissionSimulator.php` (new) — read-only comparison.
- `src/Rest/SimulatorController.php` (new) — `POST /simulator`.
- `src/Rules/RuleRepository.php` — target/action validation, new condition
  types, target columns on create/update.
- `src/Rules/RuleEngine.php` — `redirect`/`message` restrict capability rules.
- `src/Inspector/AccessInspector.php` — content-access check + shared URL
  target resolver.
- `src/Core/Database.php` — `DB_VERSION` `1.1.6`, three new rule columns and
  the `target_lookup` index.
- `src/Core/Plugin.php` — boots `ContentAccessService`.
- `src/Rest/RulesController.php`, `src/Rest/RestServer.php` — meta, payloads,
  cache reset, simulator route.
- `assets/src/components/rules/ConditionEditor.js`,
  `assets/src/components/rules/RuleFormDialog.js`,
  `assets/src/pages/RulesPage.js`, `assets/src/pages/SimulatorPage.js`,
  `assets/src/utils/ruleSummary.js`, `assets/src/utils/conditionValidation.js`,
  `assets/src/api/endpoints.js`, `assets/src/components/layout/AppLayout.js`,
  both locale files, `dist/*` (rebuilt).
- Tests: `tests/phpunit/ContentAccessEvaluatorTest.php`,
  `ContentAccessRuleContractTest.php`, `ContentAccessEnforcementTest.php`,
  `PermissionSimulatorTest.php`; `tests/phpunit/bootstrap.php` shims.
- Cypress: `cypress/e2e/rules/content-access.cy.js`,
  `cypress/e2e/rules/rule-cards-responsive.cy.js`; updated
  `cypress/e2e/rules/rule-builder.cy.js` (cards instead of `<tr>`) and
  `cypress/e2e/layout/responsive-tables.cy.js` (Rule Builder is no longer a
  table). `cypress.config.js` transport timeouts raised for this slow local
  install.

## Backups

- After the permalink fix:
  `backups/synergy-role-manager-v1.1.15-permalink-fix-20261210-1723.tar.gz`
  SHA-256 `3f11abda3aa688d846e2a94fd0dd22235935756e0b34bd43d229c13e5338ba05`
  (5,597,634 bytes, 375 entries; `gzip -t` OK, full extraction gave 307 files).
  Rollback point taken before the change:
  `backups/synergy-role-manager-v1.1.15-pre-permalink-fix-20261210-1700.tar.gz`
  SHA-256 `8920658ec4bb8c2d09a0ef719ea714c6023f495afa6226802b49b8e5351a50de`.
- After the listing-visibility pass:
  `backups/synergy-role-manager-v1.1.15-listing-coverage-20261210-1626.tar.gz`
  SHA-256 `ea277a4241557a75d83f738d0d861a04edbd1a122669be92e7096b534dee021b`
  (5,206,793 bytes, 370 entries; `gzip -t` OK, full extraction gave 304 files,
  all key files present). Same excludes as earlier archives.
- After the previous pass:
  `backups/synergy-role-manager-v1.1.15-post-stabilization-20261210-0310.tar.gz`
  SHA-256 `337fff0038262138f227c7b0f70404e1bf504129265610c7cec9b26286589e73`
  (5,197,078 bytes, 368 entries). The archive holds the docs as they were
  packed; this checksum line was added after it.
- Before this pass:
  `backups/synergy-role-manager-v1.1.15-pre-access-expansion-20261209-221700.tar.gz`
  SHA-256 `20f0e1f483757466188e8ba21dc46fe1c2626576359c1a36dbfe89c56059a781`
  (5,135,601 bytes, 351 entries).
- Earlier stabilization backup:
  `backups/synergy-role-manager-v1.1.15-pre-verification-20261209-212525.tar.gz`
  SHA-256 `ef191a1db8a7337f6f3f960a13297205c8cc91b6de8eeabce3714f8c5fe6954d`.

The license artifact `RTL_License_255c7cbb4a805598.php` still hashes to
`134014e533f02db93d96cf014695fc12ecc7ae28` (unchanged). The entry file's
temporary activation (`$rtlLicenseActive = true; $rtlLicenseState = 'active';`)
is untouched, and the live site reports schema `1.1.6`.

## Test commands

```
php vendor/bin/phpunit --testsuite main
npx cypress run --component
npm run build
node cypress/run-e2e-with-proxy-bypass.js --spec cypress/e2e/rules/content-access.cy.js
```

## Licensing: exact data structure

`AdminMenu::enqueue_assets()` localizes one object, `ARM_CONFIG`:

```php
'license' => array( 'active' => $license['active'], 'status' => $license['status'] ),
'licenseActive' => $license['active'],   // legacy scalar, kept for diagnostics
'licenseStatus' => $license['status'],   // legacy scalar
```

`wp_localize_script()` casts every SCALAR to a string before encoding, so the
browser receives (measured in the real admin, both languages):

```js
ARM_CONFIG.licenseActive === "1"        // string, never a boolean
ARM_CONFIG.license       === { active: true, status: "active" }  // real booleans
```

`readLicenseState()` reads `ARM_CONFIG.license` and accepts only a literal
`true`. It falls back to the scalar key for component tests and older
bundles, and a string `"1"` there is still treated as unlicensed. The reader
is fail-closed: missing, `undefined`, `"1"`, `1`, `"true"` and `false` all
mean locked. Server-side enforcement never reads this value; it calls
`LicenseManager::is_active()`, which reads the Gate's constant.

## Admin shell: notices above the plugin screen

`layout/admin-shell.cy.js` asserted `appBar.top === wpadminbar.bottom`. The
bar is `position: sticky` inside the shell, so at rest it sits at the shell's
own top edge. WordPress prints its admin notices inside `#wpbody-content`
above the shell (measured on this install: three notices, last one ends at
221.2 px), so the shell - and therefore the bar - starts at 221.2 px while
the admin bar ends at 32 px. The sidebar is `position: fixed` at 32 px, and
the measured rectangles show no overlap with the notices (fa: drawer
1030-1280, notices end at 990; en: drawer 160-410, notices start at 450).
The layout is correct; the assertion assumed nothing can render between the
admin bar and the shell.

The test now asserts the behaviour instead: the bar is never above the admin
bar, and its top is `max(admin bar bottom, shell top)`. That holds with and
without notices, at every viewport, and while scrolled. Result: 18/18 in
both `fa_IR` and `en_US` with the notices present.

## Version naming

- Plugin version: `1.1.15` (header and `ARM_VERSION`), unchanged.
- Database schema version: `1.1.6` (`Database::DB_VERSION`, option
  `arm_db_version`).
- The archive `synergy-role-manager-v1.1.6-content-access-20261210-0215.tar.gz`
  was named after the DB schema, not the product. It is a naming mistake only:
  the archive held product 1.1.15 with schema 1.1.6. It was renamed to
  `synergy-role-manager-v1.1.15-post-stabilization-20261210-0310.tar.gz`; no
  product file and no `Version` header changed.

## Item-level visibility (this pass)

Item rules (`target_type` `post`, or `media` with an ID) now hide the item from
every listing. Implementation: one `posts_clauses` filter that appends
`AND wp_posts.ID NOT IN (...)` with the IDs computed for the current subject.
The candidate look-up is batched (one `get_posts` for all candidate IDs, one
term query per taxonomy) and cached per request; the filter runs only outside
wp-admin, outside previews, and only for subjects who cannot `edit_post` the
item.

Capability rules are untouched: the evaluator still skips every non-content
target, and the capability engine still resolves allow/deny exactly as before.

### Permalink defect found and fixed (same pass)

The first listing filter also applied to the **singular main query**. With a
real permalink (`/%postname%/`, no `baseUrl`), an anonymous request for a
restricted post then got the theme's `404` page instead of the rule's action:
the `NOT IN` clause emptied the query, WordPress flagged a 404, and
`template_redirect` had nothing to evaluate. `?p=ID` showed the same symptom,
because the theme's 404 page is served after the same query.

Fix: `should_filter_listing()` now returns early when the query is singular
and is the main query. The item stays in that one query, so the existing
front-end path answers with the configured `403` + message (or the configured
`302` redirect). Secondary singular queries (related-post widgets) are still
filtered.

Verified with `curl` against the live site and with the new Cypress case:
anonymous real permalink → `403`, body 370 bytes, `Access restricted` +
`You do not have access to this content.`, no title in the body; the
administrator (real login) → `200` and the title present; the unrestricted
sibling post → `200` for the anonymous visitor.

## Real-browser results (this install)

Admin locale `fa_IR`, site `http://projects.test`, requests take ~15 s each.

| Spec | Result |
| --- | --- |
| `rules/content-access.cy.js` | 5 / 5 passing |
| `rules/rule-cards-responsive.cy.js` | 4 / 4 passing |
| `attribution/attribution.cy.js` | 6 / 6 passing |
| `guide/user-guide.cy.js` | 8 / 8 passing |
| `audit/audit-rollback.cy.js` | 5 / 5 passing |
| `dashboard/dashboard.cy.js` | 4 / 4 passing |
| `matrix/matrix-grid.cy.js` | 6 / 6 passing |
| `layout/responsive-tables.cy.js` | 9 / 9 passing |
| `roles/roles-crud.cy.js` | 6 / 6 passing |
| `rules/rule-builder.cy.js` | 9 / 9 passing |
| `settings/settings.cy.js` | 4 / 4 passing |
| `layout/admin-shell.cy.js` | 2 / 18 passing — blocked by WordPress admin notices |

The last four were re-run on their own after the maintenance window. Their
first attempt in the full suite was stopped by that window and proved nothing.

Two defects were found and fixed during these runs:

1. **Licensed screens were locked on a licensed site.** `wp_localize_script`
   casts scalars to strings, so `licenseActive` arrived as `"1"` and the
   fail-closed reader treated the site as unlicensed. `AdminMenu` now also
   publishes `ARM_CONFIG.license` as an object; the reader still accepts only
   a literal `true`.
2. **`POST /rules` rejected a content rule.** The route still declared
   `capability_key` as required, so a content-target payload without it got a
   400. It is optional now; the repository requires it only for a capability
   target. The same payload now returns the rule with `action_config` as a
   JSON object (`{}` when empty), not a string.

### Environment notes, not plugin bugs

- This install shows three WordPress admin notices above the plugin screen
  (WordPress 7.2 available, Action Scheduler, and "An automated WordPress
  update has failed to complete"). They push the sticky app bar down by
  about 189 px, so `layout/admin-shell.cy.js` (which asserts the app bar sits
  at the admin bar) fails at every viewport in both languages.
- The same failed automatic update put the site in maintenance mode for a
  few minutes during the full suite. The `.maintenance` file is gone now; no
  plugin action was needed.

## Known risks

- The local site answers each request in ~15 s (Xdebug on Apache). E2E runs
  are slow and use raised transport timeouts; this is a local-environment
  fact, not plugin behaviour.
- Restoration: extract the backup archive into the plugin directory and let
  the plugin run its verified schema pass. Rows are never rewritten; the new
  columns are simply unused by the older code.

## Final verification pass (2026-12-11 to 2026-12-12)

Scope: prove the shipped behaviour with browser tests and real runs, fix only
reproducible defects, and classify everything else. No feature was added.

### Full browser suite

`node cypress/run-e2e-with-proxy-bypass.js` on `http://projects.test`
(admin locale `fa_IR`): `All specs passed!` — 17 specs, 102 tests, 0 failing,
0 pending, 54 min 14 s, exit 0. This run covered the suite as it stood before
the four Cycle 3 specs below were added.

### Cycle 3 targets, each run on its own (site is slow, ~15 s per request)

| Spec | Result | What it proves |
| --- | --- | --- |
| `inspector/inspector.cy.js` | 5 / 5 | Real page inspected for a real role: verdict, per-check explanations, limitation list, role comparison, external URL refused; new: the `synergy-content-access` check row appears when a rule covers the page |
| `simulator/simulator.cy.js` | 5 / 5 | Read-only note, run button disabled until a subject and target exist, documented limitations, decision for a real page and role, hypothetical rule changes the decision and shows the difference, stored rule list identical before and after, unknown id refused, `POST /simulator` answers `read_only: true` |
| `rules/message-action.cy.js` | 2 / 2 | Rule built in the visual builder with the message action; stored text is verbatim; anonymous permalink answers `403` with that exact text and without the title; administrator gets `200`; REST single read refused with the same message |
| `rules/redirect-action.cy.js` | 3 / 3 | Real `302` with `Location`, restricted body not served, administrator not redirected, capability redirect |
| `lifecycle/expiry.cy.js` | 1 / 1 | Assignment created through the public route with a real due time (~2 min ahead, site time zone), role granted, then after the due time the sweep removes the managed role, keeps the original role, the API reports `expired`, `days_left = 0`, and the table shows the expired chip |
| `lifecycle/lifecycle.cy.js` | 4 / 4 | Assign, renew, cancel, sweep |
| `rules/media-library.cy.js` | 2 / 2 | `upload.php?mode=list` hides a restricted attachment from an author and keeps it for an administrator |

The real expiration above needed no clock change and no manual row edit: the
due time was set through the plugin's own `POST /lifecycles` route, and the
sweep ran through `POST /lifecycles/sweep` (the same function the scheduled
event calls).

### Test defects found and fixed (not product defects)

1. `redirect-action.cy.js` read `rule_action` from the `POST /rules` response,
   which returns `{id}` only. It now reads the rule back with `GET /rules/{id}`.
2. `inspector.cy.js` matched the word "limitation" in English, but the admin is
   Persian. It now asserts the list structure.
3. `media-library.cy.js` used the two OLDEST attachments, which are not on the
   first page of the library. It now uses the two newest.
4. `simulator.cy.js` clicked the run button before a subject and target existed
   (the button is correctly disabled). It now sets both first, and asserts the
   disabled state.
5. `lifecycle.cy.js` compared `expires_local` (a localised string). It now
   compares the UTC `expires_at`.

### Release candidate

`publishPackages/v1.1.15/synergy-role-manager-1.1.15.zip`
- 58 entries, 1,834,352 bytes, SHA-256
  `A2CB4164217D7EC6F2185E72969E3838D3587E0B89DA5B4C52582693400B04F0`
- `manifest.json` carries the same size and hash.
- Built with the untouched `publish.ps1`, then repaired: see the packaging
  defect below. `publish.ps1` itself was NOT changed.

Packaging defect: `publish.ps1` stages only `src/`, `languages/` and three
root files, but `AdminMenu::enqueue_assets()` enqueues
`assets/css/admin-notices.css`. The ZIP therefore lacked that stylesheet, and
the package's own PHPUnit run reported four `NoticeLayoutContractTest` errors.
The file was added and the archive rebuilt; those four errors are gone.

Package contents run through the project's PHPUnit suite from the extracted
ZIP: 678 tests, 4061 assertions, **1 failure** —
`LicenseEntryContractTest::testTheShippedArtifactIsUntouched`, because
`RTL_License_255c7cbb4a805598.php` is not in the package.

Boot check: the packaged entry file was copied to a temporary plugin directory
and included inside a real `wp-load.php`. Result: `ARM_VERSION=1.1.15`,
`Plugin` and `RuleEngine` classes load, `admin_menu` and `rest_api_init` hooks
register. The temporary directory was deleted afterwards. The package requires
no file outside itself (only `ABSPATH`/`WPINC` paths).

### Licensing: still unverified, and why

`synergy-role-manager.php` lines 142-143 set `$rtlLicenseActive = true;` and
`$rtlLicenseState = 'active';` unconditionally after the real validation block,
so every deployment reports an active license. The license artifact is also not
in the package. Real activation, validation and enforcement therefore cannot be
observed in this build, and this pass does not claim they were. The artifact's
SHA-1 is still `134014e533f02db93d96cf014695fc12ecc7ae28`.

### Environment notes

- During the first `message-action.cy.js` attempt the site answered `503`
  because WordPress had put it into maintenance mode for an automatic update.
  The run was repeated after the window closed. `.maintenance` was not deleted
  by hand.
- Cypress component suite runs in Electron: 122/122. `--browser chrome` crashes
  at spec boot with `Error: * is not a valid URL` on this machine (Cypress
  15.17 with Chrome 158); that is a fault of the local component runner.

### Backups

- Before this pass:
  `backups/synergy-role-manager-v1.1.15-final-verification-20261211-0139.tar.gz`
  SHA-256 `2356092b994b916ecc75b7dab79c2ddab4e252cbae0c66299d7ed945d241e0c5`.

### Remaining gaps and owner decisions

Gaps (reported, not passed): clean install on a second WordPress site and the
activation/deactivation/uninstall smoke test were not done (no second install;
database changes are not authorised). Direct upload file URLs stay reachable.
Taxonomy term counts include restricted content. Third-party plugin
restrictions are not inspected. Generation races KI-01/KI-02 remain as
documented.

Owner decisions: (a) keep or remove the forced license activation;
(b) whether the license artifact ships in the package; (c) fix the
`publish.ps1` staging list so a package contains `assets/css/`.
