# Full-Stack Technical Audit — Synergy Role Manager v1.1.15

- **Audit date:** 2026-12-25
- **Plugin version under audit:** 1.1.15 (working tree)
- **Audit mode:** Read-only discovery; no source, build, config, translation, test, database, or WordPress settings were modified.
- **Evidence directory:** `docs/audits/full-stack-audit-1.1.15/`
- **Canonical findings register:** `docs/audits/full-stack-audit-1.1.15/findings-register.md`
- **Final verdict:** **FAIL — release blocked pending remediation of Critical/High findings (Section 14).**

---

## 1. Executive Summary

This audit covered the full Synergy Role Manager v1.1.15 codebase and release surface: 39 plain production PHP files, 46 frontend source files under `assets/src`, 80 PHP test files, 42 Cypress specs (21 component + 21 E2E), build/publish scripts, and the packaged v1.1.15 artifact.

The audit confirms **30 findings**: **1 Critical, 5 High, 14 Medium, 7 Low, 3 Informational**. The most serious defect is a disabled license gate in the plugin entry file (also present in the packaged v1.1.15 artifact) that unconditionally forces the license to `active`; the license artifact itself is not included in the release package, and the PHPUnit suite explicitly asserts that the bypass remains. This alone blocks release.

Beyond licensing, the audit found material defects in schema recovery ordering, content-access rule evaluation and enforcement coverage, role-lifecycle safety/atomicity, data-integrity failure paths, and several frontend data-loss/error-handling paths. Static checks were clean (all 39 production PHP files and all 80 test PHP files pass `php -l`; all JSON and JS config checks pass; locale files have 514/514 parity), but syntax cleanliness does not mitigate the confirmed logic/security defects.

No regression was found in the protected F-22-R2 baseline: `AppLayout.js`, `wpAdminChrome.js`, `dist/app.js`, `dist/app.asset.php`, and the modal layout-shift E2E spec are byte-identical to the prior PASS hashes. Protected baselines F-04 and N-01 were not reopened or altered. F-05 and Stateful Compatibility remain separate outstanding items.

---

## 2. Audit Scope, Constraints, and Independence

### 2.1 In scope

- **Workstream A — Backend architecture & PHP quality:** all 37 files under `src/` plus `synergy-role-manager.php` and `uninstall.php` (39 plain production PHP files).
- **Workstream B — Security & authorization:** bootstrap/licensing, REST permissions, capability/rule safety, protected targets, lifecycle authorization, nonce/capability checks, input validation.
- **Workstream C — Licensing & gating:** entry-file gate, artifact packaging, protected endpoints, UI lock states, licensing tests.
- **Workstream D — Data integrity & schema recovery:** DDL/migrations, schema health, role/capability mutation atomicity, lifecycle persistence, audit/attribution evidence integrity, uninstall.
- **Workstream E — REST API, inspector & simulator:** route coverage, content access enforcement, inspector accuracy, metadata endpoints, simulator.
- **Workstream F — Frontend React/MUI:** all 46 files under `assets/src` (pages, components, stores, API client, contexts, theme, i18n, styles, backup).
- **Workstream G — RTL/LTR & localization:** direction handling, stylis RTL plugin, locale parity, RTL backup hygiene.
- **Workstream H — Performance, WordPress compatibility & packaging:** query patterns, migration scalability, build/publish configuration, packaged v1.1.15 artifact, external assets.
- **Workstream I — Test coverage & verification:** test inventory, coverage gaps, safe static checks, intentionally skipped dynamic tests.

### 2.2 Constraints observed

- Read-only: no production source, build artifact, translation, test/config, dependency, database, or WordPress/server setting was modified, created, deleted, or renamed.
- No destructive Git operations; the pre-existing dirty working tree (117 porcelain entries) was preserved.
- No exploit attempts, no live-site requests, no DB migrations/uninstall smoke tests, no mutating E2E runs.
- The obfuscated artifact `RTL_License_255c7cbb4a805598.php` was excluded from inspection/execution (never loaded).
- Only new audit evidence was added under `docs/audits/full-stack-audit-1.1.15/`.

### 2.3 Independence and evidence standard

Findings are based on direct source reading, deterministic static checks, and comparison with the packaged artifact. Confirmed defects are distinguished from potential risks/unverified hypotheses in the findings register. No finding relies on unexecuted runtime assumptions without being labelled accordingly.

---

## 3. Repository Baseline, Environment, and Method

### 3.1 Baseline and environment

| Item | Value |
|---|---|
| Baseline | Current working tree including pre-existing uncommitted changes |
| Pre-audit git status entries | 117 porcelain entries (preserved) |
| PHP CLI | 8.2.27 (ZTS x64), ionCube Loader v15.5.1, Xdebug v3.4.0, OPcache |
| Node / npm | v26.13.1 / 12.2.2 |
| Git | 2.55.0.windows.5 |
| WP-CLI | 2.12.0 |
| Pre-audit baseline snapshot | `C:\Users\Synergy\AppData\Local\Temp\opencode\srm-audit-1.1.15-baseline\` |

Full environment output: `environment.txt`. Coverage inventory with per-file line counts and SHA-256 prefixes: `coverage-inventory.md`. Test inventory: `test-inventory.md`.

### 3.2 Method

1. Read all 39 plain production PHP files and all 46 `assets/src` files; verified cited line ranges.
2. Read test bootstrap/contracts and inventoried all test files/methods/specs.
3. Read build/publish configuration and the packaged v1.1.15 artifact; compared entry file and package contents.
4. Executed safe static checks: `php -l` (production and tests), JSON parse validation, `node --check` on JS config files, locale parity script, package/hash checks.
5. Documented destructive or environment-mutating tests as intentionally skipped.
6. Compared final repository state against the pre-audit baseline (see `changed-files.md` / `verification-notes.md`).

### 3.3 Checks executed (summary)

| Check | Result | Evidence |
|---|---|---|
| `php -l` production PHP | 39 files, 0 failures | `static-php-lint.txt` |
| `php -l` test PHP | 80 files, 0 failures | `static-php-lint-tests.txt` |
| JSON parse (`translation.json` en/fa, `composer.json`, `package.json`) | 4 files, 0 failures | `static-json-validation.txt` |
| `node --check` JS config files | 4 files, 0 failures | `static-js-config-check.txt` |
| Locale parity | 514 flat keys each; 481 string + 33 array leaves; 0 missing/empty | `static-locale-parity.txt` |
| Package/artifact evidence | artifact SHA-1 matches pin; artifact absent from package; override present in packaged entry | `package-v1.1.15-evidence.txt` |
| Protected F-22-R2 hashes | 5/5 match prior PASS report | `verification-notes.md` |

### 3.4 Intentionally skipped dynamic checks

- PHPUnit suites (main, unlicensed, unverified) — skipped to keep the audit strictly read-only and avoid cache/state side effects; additionally, the main licensing contract currently asserts the bypass (SRM-1115-002), so a green run would not validate production behavior.
- Cypress component and E2E suites — skipped (browser runs may write screenshots/videos/cache and require a live WordPress instance; E2E can mutate site data).
- Live WordPress REST/archive/feed enforcement requests — skipped (read-only mission).
- DB migration, rollback, uninstall smoke tests — destructive/mutating; documented in `safe-test-results.md`.
- `npm run build` / package creation — would modify `dist/` and publish artifacts; skipped.

---

## 4. Architecture and Subsystem Map (Workstream A — Backend)

### 4.1 Composition

- **Entry/bootstrap:** `synergy-role-manager.php` defines constants, loads licensing state, registers autoloader/hooks, and boots `Core\Plugin`; `uninstall.php` removes tables/options.
- **Core:** `Plugin`, `Activator`, `Deactivator`, `Database`, `Cleanup`, `Identity`, `InputValidator`, `IpHelper`, `OwnedRoleRegistry`, `ProtectedTargets`.
- **Rules:** `RuleRepository` (validation/persistence/order), `RuleEngine` (capability map_meta_cap filtering and condition evaluation).
- **Access:** `ContentAccessEvaluator` (content rule decisions), `ContentAccessService` (WordPress hooks for template/REST/listing/media), `PermissionSimulator`.
- **Lifecycle:** `RoleLifecycleService` and `RoleLifecycleRepository` (time-limited role assignments, expiration sweep, settings).
- **Tracking/Audit:** `AttributionResolver`, `BacktraceTracker`, `SnapshotManager`, `CoreBaselineReference`, `AuditLogger`, `RollbackService`.
- **Inspector:** `AccessInspector` (URL access explanation).
- **REST:** `RestServer` shared permission; controllers for Roles, Matrix, Rules, Capabilities, Attribution, Audit, Lifecycle, Inspector, Simulator, Settings.
- **Licensing:** `LicenseManager` (reads constants), entry-file gate, admin notices, UI license state.

### 4.2 Observations

- Autoloading and hook registration are conventional and readable; all files pass PHP lint.
- The backend contains several duplicated policy/decision paths (e.g., protected capabilities, content evaluation vs capability engine, inspector vs enforcement) that have drifted, producing findings SRM-1115-005/008/019/021.
- Several multi-step mutations rely on WordPress role/user mutators without read-back verification or compensating rollback (SRM-1115-013/020).
- Migration logic is centralized but order-sensitive and assumes partially complete tables (SRM-1115-003).
- The entry file contains an explicit temporary license override that is now unconditional (SRM-1115-001).

---

## 5. Security, Authorization, and Protected-Target Policy (Workstream B)

### 5.1 Confirmed findings

- **SRM-1115-001 (Critical):** License gate disabled by unconditional override; packaged artifact mirrors override and excludes license file. See register for full evidence.
- **SRM-1115-008 (Medium):** Protected-capability denylist has only 9 capabilities; unscoped rules can apply to administrators via `RuleEngine::filter_map_meta_cap()`, risking admin lockout for capabilities like `edit_posts`, `manage_plugins`, `edit_others_posts`.
- **SRM-1115-009 (Medium):** Lifecycle `assign()`/cancel/expiry paths do not consult `ProtectedTargets`; the `administrator` role can be assigned and later removed, and no actor ownership/promote capability check is performed in the service.
- **SRM-1115-013 (Medium):** Role/capability mutations and rollback paths do not verify persistence or roll back on partial failure, so authorization state can diverge from intent.
- **SRM-1115-019 (Medium):** Inspector's access findings are inaccurate for page capabilities, private/draft page cases, administrators with content rules, and role-scoped rules.
- **SRM-1115-022 (Low):** Redirect validator accepts protocol-relative URLs (`//host`) as relative; mitigated at render by `wp_safe_redirect()`.
- **SRM-1115-023 (Low):** Uninstall misses lifecycle options on single-site and only iterates default 100 multisite sites (ownership ledger preservation is intentional).

### 5.2 Positive controls observed

- REST routes use a shared `manage_options` permission callback (`RestServer::check_permission`); capability-based authorization is consistently required at the route boundary.
- Matrix transitions are protected by `ProtectedTargets::denies_matrix_transition()` (administrator capability revocation blocked).
- `ProtectedTargets::denies_rule_scope()` blocks rules explicitly targeting the administrator role, and protected capabilities are rejected in `RuleRepository::validate()`.
- Input validation is centralized (`InputValidator`, repository validation) and SQL uses prepared statements in reviewed paths.
- License gating is applied to 14 controller callbacks (Attribution, Audit, Rules) plus several services; the gaps are inconsistency issues (SRM-1115-007), not a total absence of gating beyond SRM-1115-001.

### 5.3 Policy notes

- `manage_options` exemption and REST write exemption in content access are documented design choices; residual risk depends on threat model (PR-09/PR-10).
- Storage-read failures fail open by documented design; product/security owner should confirm this matches the site's protection requirements.

---

## 6. Licensing and Enforcement Consistency (Workstream C)

### 6.1 Confirmed findings

- **SRM-1115-001 (Critical):** Disabled loader + unconditional override in entry file and packaged artifact; license file not packaged. All license-protected features unlocked on every install.
- **SRM-1115-002 (High):** `LicenseEntryContractTest` asserts the override is preserved and forbids a `LicenseGate.php`; bootstrap predefines license constants from fixtures and only maps active/inactive scenarios, masking entry behavior and leaving six edge fixtures unexercised.
- **SRM-1115-007 (Medium):** `PUT /settings` has no license gate while UI locks settings as license-protected; inactive-license test covers only `get_settings()`.
- **SRM-1115-026 (Low):** Rules/Attribution/Audit pages still fetch protected endpoints on mount when license is inactive, producing 403 noise/dual error+notice states.
- **SRM-1115-027 (Low):** External CDN font import creates third-party request/privacy/CSP/offline risk.

### 6.2 Gating map (static)

- Gated with `LicenseManager::is_active()`: Attribution (5 callbacks), Audit (3), Rules (6), plus `RollbackService`, `BacktraceTracker`, `SnapshotManager`, `AttributionResolver`, and `Plugin::post_upgrade_reconcile`.
- Not gated beyond shared `manage_options`: `SettingsController::update_settings()`, core roles/matrix/capabilities/lifecycle/inspector/simulator endpoints (some intentionally core).
- Constants: `SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE` / `..._STATE` defined conditionally in entry file; frontend reads localized config and fails closed.

### 6.3 Packaging and artifact

- Working-tree `RTL_License_255c7cbb4a805598.php` is untracked, ionCube-encrypted (111,115 bytes), SHA-1 `134014e533f02db93d96cf014695fc12ecc7ae28`, matching the pin in the entry file.
- `publish.ps1` `RootFiles`/`ExcludedPaths` exclude the artifact; `publishPackages/v1.1.15/synergy-role-manager/` contains no license file, no `assets/src`, and no `tests`.
- Packaged entry file lines 86-152 mirror the override; package zip SHA-256 `A2CB4164217D7EC6F2185E72969E3838D3587E0B89DA5B4C52582693400B04F0`.

---

## 7. Data Integrity, Schema Recovery, and Lifecycle State (Workstream D)

### 7.1 Confirmed findings

- **SRM-1115-003 (High):** `create_tables()` runs `migrate_identity_storage()` and `migrate_audit_object_key()` before `dbDelta()`. Missing `role_key` makes `ADD COLUMN item_hash ... AFTER role_key` fail and blocks `dbDelta`; missing `object_key` makes `migrate_audit_object_key()` return false and blocks `dbDelta`; `object_lookup` is dropped before the widening ALTER (index lost on ALTER failure); `schema_health()` queries `item_hash` even when absent; identity migration does a full-table `SELECT *` plus per-row updates.
- **SRM-1115-010 (Medium):** Lifecycle orphan row on `add_role()` failure; non-atomic renew/cancel/expiry; cancel/expire report success/`expired` even when role removal fails and consume claim; `process_expired()` claims without re-checking expiry so renewal between due and claim can still expire; `search_users()` hard-limited to 20.
- **SRM-1115-011 (Medium):** Lifecycle settings writes `behavior` before validating `expiring_days`; invalid days returns 400 after partial write; `update_option()` results ignored.
- **SRM-1115-013 (Medium):** Matrix bulk updates claim atomicity but apply sequentially without verification/rollback; duplicate entries distort `before_state`; `RolesController::update_role()` can partially apply rename/caps; rollback restores are unverified and failure marking can leave retryable entries that re-apply.
- **SRM-1115-020 (Medium):** Backtrace/attribution recorded on `pre_update_option_*` before persistence (false evidence on failed write); `SnapshotManager::diff_states()` uses key presence only (absent→false counted as added, true↔false missed); `OwnedRoleRegistry::register/unregister` and `AttributionResolver::upsert_attribution/apply_layer3_classification` ignore write results; `Activator::activate()` calls `reconcile_all()` despite failed schema (`SRM-1115-024`, Low).
- **SRM-1115-023 (Low):** Uninstall option/site coverage gaps.

### 7.2 Positive controls observed

- `Database` has explicit schema verification (`schema_ok()`, `schema_health()`, `record_schema_error()`) and refuses to advance version on failure; duplicate identity detection runs before mutations.
- `OwnedRoleRegistry` has token/fingerprint validation and read-back verification for generation tokens (`verify_generation` path).
- `RoleLifecycleService` uses an option-based lock for sweeps and conditional `claim()` for duplicate-execution protection; `keep_reason()` preserves roles held before grant or covered by another active assignment (but does not protect administrator as noted).
- Rollback `force_override_attribution()` verifies insert/update results; several attribution paths log storage failures rather than silently claiming success.

---

## 8. Content Access Enforcement, REST API, Inspector, and Simulator (Workstream E)

### 8.1 Confirmed findings

- **SRM-1115-004 (High):** `ContentAccessEvaluator::decide()` returns inconclusive immediately on unknown condition, contradicting documented continue semantics; an earlier unknown rule suppresses later restricting rules. `conditions_result()` returns unknown if any condition is null even under OR (`true OR unknown` fails to match).
- **SRM-1115-005 (High):** `evaluate_ip()` returns raw match result without `RuleEngine`'s action-polarity inversion for deny/redirect/message, so allow-list-style deny rules restrict the wrong client set.
- **SRM-1115-006 (High):** Enforcement gaps: REST route regex skips `/wp/v2/block-renderer/<name>` and `/oembed/1.0/embed`; `/wp/v2/search` and `/wp/v2/comments` match but map to non-post-type targets; `target_for_request()` leaves `post_type=''` for taxonomy archives/search/feeds; `filter_listing_clauses()` excludes only item-rule denied IDs, not whole-archive post-type/taxonomy rules; `denied_post_ids()` uses `current_user_can()` for the current user instead of passed `$user_id` (latent for non-current callers).
- **SRM-1115-019 (Medium):** AccessInspector inaccuracies (missing `edit_others_pages`/`edit_published_pages`, incomplete draft/private checks, direct evaluator call ignores admin exemption, `role_scope` compares role key to literal `'role'` so always empty).
- **SRM-1115-021 (Low):** `CapabilitiesController` builds unused `$attribution_lookup` and omits attribution fields; `RulesController::get_meta()` exposes 4 legacy condition types while 10 are supported; `RuleRepository::get_all()` orders `priority ASC, id DESC` vs evaluator `id ASC`.
- **SRM-1115-022 (Low):** Protocol-relative redirect URL accepted as relative; mitigated by `wp_safe_redirect()`.
- **SRM-1115-025 (Low):** `RuleFormDialog` condition cards keyed by index with per-card local draft state (e.g., `ipDraft`) risk misattached input after reorder/remove.

### 8.2 Positive controls observed

- REST content enforcement intentionally limits to reads; writes remain with WordPress capability checks (documented).
- Admin/preview contexts and `manage_options` subjects are exempt by documented policy; storage failures fail open by design.
- `PermissionSimulator` and REST controllers validate inputs; request-token guards exist in Inspector/Simulator pages for stale responses.
- `RulesController::list_rules/get_rule` decode `action_config` JSON consistently; no stale string-shape defect found (candidate rejected).

---

## 9. Frontend React/MUI Behavior and Data Flows (Workstream F)

### 9.1 Confirmed findings

- **SRM-1115-012 (Medium):** `settingsModel` records fetch error but `SettingsPage` never renders it; defaults 30/90/true become editable and can overwrite stored settings after a failed fetch.
- **SRM-1115-014 (Medium):** `ConditionEditor` parses/serializes ID lists on every keystroke (`.join(', ')`), erasing trailing commas/separators and making multi-ID entry impossible for `user_identity`, `content_item`, `taxonomy`.
- **SRM-1115-015 (Medium):** `RulesPage` filtered reorder uses index in full list, swapping with hidden rules; two sequential non-atomic `updateRule` calls can half-apply priorities; controls active during save; `fetchAll()` unconditional even when unlicensed; refetch error hidden when list nonempty.
- **SRM-1115-016 (Medium):** Matrix checkboxes and discard not disabled while saving; `saveBulkChanges` clears pending after response then refetches, losing toggles made during in-flight save.
- **SRM-1115-017 (Medium):** `AuditPage` calls unguarded `JSON.parse` on `before_state`/`after_state` during render, crashing on malformed/legacy JSON.
- **SRM-1115-018 (Medium):** Lifecycle CreateDialog loads only first 20 users once, swallows errors to empty list, no search/load-more, dialog state never reset; `updateSettings` lacks saving/error handling so Save disabled is ineffective; sweep notification omits `failed`/`locked`; refetch errors hidden when list nonempty.
- **SRM-1115-026 (Low):** Protected pages fetch on mount while license inactive.
- **SRM-1115-029 (Informational):** User guide uses content text as keys (duplicate text risk).
- **SRM-1115-030 (Informational):** Dashboard partial source failures summarized globally; four-source count assumption; no per-card error state.

### 9.2 Positive controls observed

- Common components (`PageHeader`, `SourceChip`, `ResponsiveTable`, `StateViews`, `LicenseNotice`) reviewed as sound.
- `AttributionPage` renders resolved/baseline error/retry separately and gates tabs/actions by license; `AuditPage` rollback dialog disable logic is sound; `DashboardPage` handles all-sources-failed and partial warning.
- `matrixModel.discardChanges()` is followed by `fetchMatrix()` in `MatrixPage` (rejected "discard never refreshes" candidate).
- `InspectorPage`/`SimulatorPage` use request tokens to guard stale responses; read-only behavior preserved.
- Theme z-index layering (modal 10000, snackbar 10010, tooltip 10020 above WP admin menu 9990, below admin bar 99999) and RTL label handling reviewed without confirmed defect.

---

## 10. RTL/LTR, Localization, and UI/UX (Workstream G)

### 10.1 Confirmed observations

- **SRM-1115-027 (Low):** `assets/src/styles/global.scss:1` imports Vazirmatn from jsDelivr (external request/privacy/CSP/offline risk).
- **SRM-1115-028 (Informational):** `assets/src/...bak-rtl-20261028-004229` backup remains in source tree; not imported by webpack entry and `assets/src` is excluded from package, so no runtime effect.
- **SRM-1115-026 / 029 / 030:** UI/licensing/guide/dashboard items as above.

### 10.2 RTL/LTR verification notes

- `stylisRtlPlugin.js` intentionally avoids double-flipping physical left/right (F-RTL-1) while flipping logical margins/paddings/borders/text-align; reviewed without confirmed defect.
- `i18n/index.js`/`wpLocale.js` support only `en`/`fa`, fallback `fa`, direction derived from `ARM_CONFIG.isRtl`; `AdminMenu.php` localizes nested license object; frontend fails closed.
- Locale parity: `en` and `fa` each have 17 top-level keys, 514 flattened keys, 481 string leaves + 33 array leaves (`guide.sections.*.controls/steps/screenshots`), 0 missing keys, 0 empty strings, valid JSON.
- Protected F-22-R2 baseline: `anchor={drawerSide}` on permanent Drawer and `syncDrawerInset()` + body/html MutationObserver in `wpAdminChrome.js` untouched; all five protected files match prior PASS hashes. No F-04/N-01 changes or regressions found in reviewed files.

---

## 11. Performance, WordPress Compatibility, and Packaging (Workstream H)

### 11.1 Observations

- **Migration scalability (SRM-1115-003):** `migrate_identity_storage()` loads entire identity tables with `SELECT *` and updates per changed row; on large sites this can be slow/memory-heavy during upgrade.
- **Uninstall multisite scale (SRM-1115-023):** `get_sites(['fields'=>'ids'])` defaults to 100, leaving sites beyond 100 uncleaned.
- **REST metadata waste (SRM-1115-021):** `CapabilitiesController` queries attributions and builds an unused lookup on every request.
- **Rule ordering (SRM-1115-021):** tie order `id DESC` vs evaluator's documented `id ASC` can affect deterministic evaluation.
- **External CDN asset (SRM-1115-027):** adds third-party latency/privacy/CSP dependency to every admin page load.
- **Packaging:** `publish.ps1` excludes `assets/src`, `node_modules`, `vendor`, `tests`, `cypress`, `.git`, composer/package files, and webpack config; includes `src`, `languages`, `dist`, entry files. v1.1.15 package contains no tests/src assets/license artifact. Build outputs (`dist/app.js`, `app.css`, `app.asset.php`, images) present.
- **WP compatibility:** No runtime compatibility matrix was executed (PR-01); static review found conventional WordPress APIs (options, roles, REST, hooks) and PHP 8.2-compatible syntax across all production files. Minimum WP/PHP version claims are unverified.
- **Database engine variance (PR-05):** index-width/ALTER behavior across MySQL/MariaDB variants was not executed; static analysis flagged the index-drop-before-ALTER risk (SRM-1115-003).

### 11.2 Test/tooling configuration observations

- `package.json` scripts include `test:php`, `test:component`, `test:e2e`, `test:all`, `test:release`, `build`, `package:publish`.
- `phpunit.xml` includes `tests/phpunit`, `tests/phpunit-unlicensed`, `tests/phpunit-unverified` (duplicate unverified entry) and contains stale `LicenseGate` references.
- `webpack.config.js` entry is `assets/src/index.js`; backup `.bak-rtl-*` is not imported.

---

## 12. Test Coverage and Verification Gaps (Workstream I)

### 12.1 Inventory (static count)

| Area | Count |
|---|---|
| Production PHP (plain) | 39 files (37 `src/` + entry + uninstall) |
| Excluded obfuscated artifact | 1 file (`RTL_License_255c7cbb4a805598.php`) |
| Frontend `assets/src` | 46 files (42 JS, 2 locale JSON, 1 SCSS, 1 backup) |
| PHPUnit test files total under `tests/` | 80 |
| Main `tests/phpunit` test classes | 60 files / 690 `function test*` methods |
| `tests/phpunit` support files | 5 (bootstrap, WpShim, ARMTestRole, ARMTestWPDB, upgrade shim) |
| `tests/phpunit-unlicensed` | 2 files / 21 methods |
| `tests/phpunit-unverified` | 2 files / 8 methods |
| License fixtures | 6 files |
| Cypress component specs | 21 |
| Cypress E2E specs | 21 |
| Other Cypress files | 8 (support/config/README) |

Full inventory: `test-inventory.md`.

### 12.2 Coverage gaps tied to findings

- Licensing: main contract asserts bypass (SRM-1115-002); bootstrap masks entry logic; only active/inactive scenarios wired despite 6 fixtures; `PUT /settings` untested inactive.
- Content access: no tests for continue-after-unknown, OR with true+unknown, IP action-polarity parity, block-renderer/oEmbed/search/comments routes, taxonomy archive post_type, listing filtering for post-type/taxonomy rules, or non-current `$user_id` in `denied_post_ids()`.
- Schema recovery: `SchemaRecoveryTest` (21) models missing tables/dbDelta column additions but not missing `role_key`/`object_key` ordering, index loss on failed ALTER, or `schema_health()` missing-column behavior.
- Lifecycle: 28 `RoleLifecycleTest`, 8 `LifecycleSchedulingTest`, 4 `LifecycleSettingsTest`, 16 `LifecycleReconciliationTest` — none cover `add_role`/`remove_role` failure paths, admin-role protection, claim/renewal race, partial settings write, or >20 user search.
- Data integrity: no failure-injection tests for matrix/role/rollback writes or tracking/attribution write failures and true↔false snapshot diffs.
- Frontend: specs cover many UI contracts but not failed-settings-fetch overwrite, matrix in-flight toggle loss, >20 users/search/stale dialog state/sweep failed counts, multi-ID keystroke entry, filtered reorder, or malformed audit JSON.
- Protected baseline: F-22-R2 prior PASS evidence and hashes intact; F-04/N-01 not reopened.

### 12.3 Verification gaps

See PR-01..PR-11 in findings register (WP/PHP compatibility matrix, live enforcement runtime, obfuscated artifact behavior, admin lockout runtime, DB engine variance, RTL/visual/browser/a11y, settings runtime nuance, documented fail-open/exemption policies, unverified historical test counts).

---

## 13. Findings Register Summary, Remediation Roadmap, and Regression Test Plan

### 13.1 Severity distribution

| Severity | Count | IDs |
|---|---:|---|
| Critical | 1 | SRM-1115-001 |
| High | 5 | SRM-1115-002, 003, 004, 005, 006 |
| Medium | 14 | SRM-1115-007 .. 020 |
| Low | 7 | SRM-1115-021 .. 027 |
| Informational | 3 | SRM-1115-028 .. 030 |
| **Total** | **30** | |

### 13.2 Recommended remediation order

1. **Immediate release blocker (P0):** SRM-1115-001 (restore license gate, remove override, package/provision artifact) and SRM-1115-002 (replace tests that assert the bypass, cover all fixtures). Verify packaged artifact behavior in a clean install.
2. **P0/P1 security & enforcement:** SRM-1115-003 (schema recovery ordering/index safety), SRM-1115-004/005/006 (content evaluator fail-open, IP polarity, REST/archive/listing coverage), SRM-1115-007 (settings license gate), SRM-1115-008 (protected capability/admin rule safety), SRM-1115-009/010 (lifecycle admin-role protection and atomicity).
3. **P1 data integrity & frontend data-loss:** SRM-1115-011, 012, 013, 014, 015, 016, 017, 018, 019, 020.
4. **P2/P3 hardening & hygiene:** SRM-1115-021 .. 030; address PR-01..PR-11 via runtime test matrix and product decisions on documented fail-open/exemption policies.

### 13.3 Regression test plan (minimum)

- **Licensing:** entry-file subprocess tests for all 6+ fixture states (`active`, `inactive`, `missing`, `tampered`, `truthy`, `no-method`, `throws`, `production-name-active`); package-content test; inactive-license tests for every protected endpoint (including `PUT /settings`); frontend locked-screen request-suppression tests.
- **Schema:** missing `role_key`/`object_key`, failed widening ALTER restores index, missing `item_hash` health check, large-row batch/idempotency; activation skips reconcile on schema failure.
- **Content access:** three-valued logic truth table; continue-after-unknown; IP polarity parity with `RuleEngine`; route coverage (block-renderer, oEmbed, search, comments, posts/media); taxonomy/search/feed target post_type; listing clauses for post-type/taxonomy rules; non-current `$user_id`; admin exemption parity in inspector.
- **Lifecycle:** protected-role assignment/cancel/expiry rejection; `add_role`/`remove_role` failure cleanup/claim release; renew-vs-claim race/expiry re-check; validate-all-then-write settings; paginated user search >20; UI dialog reset/error states/sweep counts.
- **Data integrity:** matrix/role/rollback failure injection + read-back; rollback retry idempotency; failed option/DB write produces no false evidence; `diff_states()` absent→false/false→true/true→false; uninstall single-site options and multisite >100 sites.
- **Frontend:** settings fetch failure blocks save; condition multi-ID keystroke typing; filtered reorder visible neighbors only; in-flight matrix toggle retention; malformed audit JSON fallback; user guide duplicate-key; dashboard per-card error.
- **Protected baselines:** retain F-22-R2 hash/runtime checks; no changes to F-04/N-01 surfaces.

Full per-finding required fields (root cause, triggers, expected vs actual, impact, reproduction/evidence, confidence, remediation direction, regression test) are in `findings-register.md`.

---

## 14. Final Verdict

**Verdict: FAIL**

The release is **not fit for production/release** in its current state. A Critical licensing bypass is present in both the working tree and the packaged v1.1.15 artifact, is reinforced by the test contract, and the license artifact is not even included in the package. Five High findings add release-blocking risk across schema recovery, content-access evaluation/enforcement, and test integrity. The remaining Medium/Low/Informational findings and the unexecuted dynamic verification matrix must be addressed or explicitly accepted by the product/security owner before a clean verdict can be issued. No unconditional clean bill of health is issued; F-05 and Stateful Compatibility remain separate outstanding items, and protected baselines F-04, N-01, and F-22-R2 show no regression.
