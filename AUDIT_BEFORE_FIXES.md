# AUDIT BEFORE FIXES — Advanced Role Manager v1.1.6

**Generated:** Phase 0, controlled maintenance task · **Date:** 2026-10-18 · **Mode:** read-only (no source file edited; no DB statement executed; no E2E/DB-writing test run).

Method note: every code finding below was re-verified against the current files during this phase and cites exact `file:line` references captured this session. Operator-provided live-database observations are marked as such and were **not** independently re-verified (no DB access was executed — see "Not reproducible this phase"). Prior audit claims were never trusted without a fresh code check.

---

## 1. Environment inventory (verified)

| Item | Value | Evidence |
|---|---|---|
| Plugin root | `D:\wamp64\www\wordpressProjects\wp-content\plugins\advanced-role-manager` | directory listing |
| Plugin version (header) | `1.1.6` | `advanced-role-manager.php:6` |
| Version constant | `ARM_VERSION = '1.1.6'` | `advanced-role-manager.php:29` |
| readme stable tag | `1.1.6` | `readme.txt:7` |
| CHANGELOG entry | `[1.1.6] - 2026-10-18` | `CHANGELOG.md:8` |
| package.json version | **missing entirely** | `package.json` (no `version` key) |
| WordPress (this install) | `7.1.3`, `wp_db_version 61833` | `wp-includes/version.php:19,26` |
| readme "Tested up to" | `6.7` — **stale** vs actual install | `readme.txt:5` |
| PHP (CLI) | `8.2.27` (Xdebug 3.4.0 loaded) | `php -v` |
| Table prefix | `wp_` → plugin tables `wp_arm_*` | `wp-config.php:74`; `ARM_TABLE_PREFIX 'arm_'` at `advanced-role-manager.php:36` |
| Multisite | none (`WP_ALLOW_MULTISITE`/`MULTISITE` absent from wp-config.php) | wp-config grep; `uninstall.php` still carries defensive multi-site branch |
| Git | **not a repository** (`.gitignore` exists, no `.git/`) | directory listing |
| DB schema version (code) | `Database::DB_VERSION = '1.1.2'` | `includes/Core/Database.php:65` |
| DB schema version (live) | `1.1.2` (operator-provided; not re-verified this phase) | operator data |
| Plugin-owned options | `arm_db_version`, `arm_schema_error`, `arm_baseline_captured`, `arm_settings` | `Database.php:29,70`; `Activator.php`; `uninstall.php:39-41` |
| Custom tables (6) | `core_baseline`, `snapshots`, `source_attribution`, `backtrace_log`, `audit_log`, `rules` | `uninstall.php:23-30`; `Database::REQUIRED_COLUMNS` (per test double usage) |

## 2. Backup and recovery procedure (verified)

- The only in-repo evidence of a backup system is `.freebuff/project-id` (37-byte UUID, mtime 2026-10-08 01:36). This is a **marker file, not a restorable backup**; whether the external tool keeps real copies is not verifiable from inside this directory.
- A recursive search for `*.zip` / `*.sql` / `*.bak` / `*.tar` over `wp-content` (excl. `node_modules`) found **no restorable backup of this plugin** (search was truncated by timeout, so "none found" is scoped, not exhaustive).
- No `.git` history exists.
- **Consequence per task rules:** before **any** file modification (Phase 1+), a fresh timestamped backup of every file to be modified must be created (destination outside the project, e.g. the approved temp area), and the operator should confirm their reported backup's location or authorize plan-B. Until then: **no modifications**.

## 3. Test inventory and verified baseline

### PHPUnit (safe, hermetic — executed)

- Config: root `phpunit.xml` → bootstrap `tests/phpunit/bootstrap.php`, suite `main` = `tests/phpunit`, `failOnWarning`/`failOnRisky` = true.
- Bootstrap is a **fully in-memory WP double**: `$GLOBALS['wpdb'] = new ARM_TestWPDB()` (`bootstrap.php:460`); all WP functions are array-backed shims; grep for `file_put_contents|fopen|mkdir|curl_|fsockopen|mysqli|PDO` across `tests/phpunit` returns **no matches** → the suite cannot touch the live DB or disk.
- Inventory: **11 test files, 165 test methods** (verified by parsing files; per-file counts: AttributionEvidence 12, AttributionSeed 6, BaselineRecovery 6, DeleteRuleAudit 7, IpHelper 11, RuleEngine 49, RuleRepository 30, RulesControllerContract 11, SchemaIndexLimit 13, SchemaRecovery 20).
- **Fresh baseline run (this session): `OK (165 tests, 560 assertions)`** in 2.02 s via `php vendor\phpunit\phpunit\phpunit --do-not-cache-result` (cache write suppressed so no project file was touched; prior cache snapshotted to temp first).

### Stale-cache forensics (resolved by the fresh run)

- `.phpunit.result.cache` holds **44 `defects` entries** (values 3=Failure, 4=Error) and **168 `times` ids**; a helper script proved **all 44 defect ids also have `times` entries**, and **3 times-ids are orphans** not present in the current suite (`testDenyWinsOverLowerPrecisionAllowAtAnyPriority`, `testPutDatabaseFailureReturns400`, `testCreateOnDatabaseFailureReturns400WithoutId` — renamed/superseded tests). PHPUnit 9 never prunes old `defects` entries, so cache content is cumulative archaeology, not state.
- Disambiguation required by the task: **existing test failures = none; new failures = none.** The 44 cache defects are historical (pre-fix iterations), superseded by the verified green run. The cache file is **not** gitignored (`.gitignore` lacks the entry) — release-hygiene item.

### Cypress / E2E

- `cypress ^15.17.0`; `node_modules/.bin/cypress.cmd` exists (Node v24.11.0), **but** `cypress-install.log`'s tail records a download **checksum/size verification failure** (expected 252,206,648 B vs computed 159,037,346 B) — binary usability is **not trusted**.
- `cypress.config.js:26` pins `APP_URL: http://projects.test`; `e2e.attribution.cy.js:34-89` mutates the **first live baseline row** (flips `is_core`, writes labels `plugin:cypress-test` / `manual:cypress-test`) with **no cleanup hook**. Rule 6 applies: E2E is **skipped unless a verified isolated DB is provided**; a URL/DB guard must be added before any run.

## 4. Schema migration and lifecycle hooks (verified)

- `Plugin::init()` (`includes/Core/Plugin.php:39-69`): `init` → textdomain; `plugins_loaded` → `Database::maybe_upgrade()` (admin/cron-guarded, `Database.php:597-614`); REST routes on `rest_api_init`; `arm_daily_cleanup` scheduled daily (`Plugin.php:65-68`).
- `Database::ensure_schema()` (`528-546`): per-request guard; healthy fast-path = stored version `=== '1.1.2'` **and** `missing_tables()` empty → true, **without a column probe** (comment `536-539` says columns are probed during recovery only).
- `Database::run_recovery()` (`556-585`): `schema_health()` (probes `missing_columns` — `175-200`) → `create_tables()` → only then `update_option(arm_db_version)` → `clear_schema_error()` → `CoreBaselineReference::maybe_recover_baseline()`.
- `Activator::activate()` → create_tables → baseline capture → `AttributionResolver::reconcile_all()` (`Activator.php:58-64`).
- `Cleanup::run()` (`Cleanup.php:35,45`) — daily cron deletes aged audit/backtrace rows only; **no reconcile**.
- `upgrader_process_complete` grep over `includes/**`: **0 matches** → no reconcile path on WP/plugin upgrades (see AF-03 reconcile-gaps note; the task's Phase 2E requires verifying this lifecycle).
- Baseline semantics: `CoreBaselineReference::capture_initial_baseline()` marks every registered role/cap at capture time with `'is_core' => 1` (`CoreBaselineReference.php:70,81`) — "present at initial snapshot", not "verified core". The plugin's read map `get_baseline_map()` filters `is_core = 1` (`279-289`).

## 5. Finding register (all verified against current source this session)

Codes: severity H/M/L · status: **Confirmed** (code-level) / **Confirmed + live evidence** (matches operator data) / Design limitation.

### AF-01 — Manual provenance can never be set for items outside the baseline (ex-F1) · M · Confirmed
- Evidence: REST route exists — `includes/Rest/AttributionController.php:63` (callback) and handler `add_baseline_entry` (`151-174`) calling `CoreBaselineReference::add_manual_entry` (`CoreBaselineReference.php:352-375`, inserts into baseline **without** touching `source_attribution`, only invalidating the cache at `:372`). Frontend endpoint + thunk exist (`assets/src/api/endpoints.js:36`, `assets/src/store/attributionModel.js:76-77`), but **no page/component calls `addBaselineEntry`** (repo-wide grep: only the definition sites) — `AttributionPage.js` uses only the override dialog.
- Impact: an admin cannot record provenance for a role/cap not present in the captured baseline; the intended workflow (readme FAQ v1.1.x; override panel copy) is half-built → REST + thunk + i18n bits are live-but-dead code.
- Fix direction (Phase 2, prefers completing the supported workflow): add an "Add entry" dialog to AttributionPage driving `POST /attribution/baseline`; decide whether `add_manual_entry` must also seed/force the matching attribution row (document the choice); regression tests (REST 201/400 paths + thunk wiring).

### AF-02 — Free-form manual source labels are stored as `unknown` + `high` + `manual_override` (ex-F2) · M · Confirmed + live evidence
- Evidence chain: override dialog free-text input (`AttributionPage.js`, `overrideSource` state via `onChange` of `baseline-override-source-input`) → REST `override_baseline_entry` (`AttributionController.php:176-195`) → `CoreBaselineReference::override_entry` (`301-344`) → `AttributionResolver::force_override_attribution` (`AttributionResolver.php:82-128`) which hard-codes `'confidence' => 'high'`, `'resolved_by_layer' => 'manual_override'`, `'is_manually_overridden' => 1` (`91-93`) regardless of label validity; `source_type_from_label` (`350-367`) maps any unrecognized label to `'unknown'` (`:366`).
- This exactly explains the operator's single live `unknown/high` row (`capability / access_rule_test_page / role_test_user`) from a manual free-text edit.
- Impact: invalid/ambiguous labels get maximum confidence and become permanent (override-ranked, reconcile-protected); confidence semantics are corrupted.
- Fix direction (Phase 2B): documented label policy — accept `plugin:<slug>`, `theme:<slug>`, `mu-plugin`, `core`, `manual` (+ explicit fully-known literal set); reject invalid labels with REST 400 + inline dialog error; invalid input must **never** downgrade/upgrade rows; historical overrides are preserved as-is (no silent rewrite); regression tests for each label class.

### AF-03 — No reconcile on plugin/WP upgrade; cron never reconciles (ex-F3) · M · Confirmed
- Evidence: `reconcile_all()` call sites verified by grep = `Activator.php:64` (this plugin's activation), `AttributionController.php:131` (manual REST button — wired in UI `AttributionPage.js:69,79`, i18n `attribution.reconcile`), internal self-heals `AttributionResolver.php:437,712`. `Plugin.php:65-68` schedules `arm_daily_cleanup` → `Cleanup::run()` deletes aged log rows only. **No `upgrader_process_complete` hook exists** (`Core/` action grep).
- Impact: when the plugin itself is upgraded (the exact situation that shipped the v1.1.6 evidence fix), no automatic reconciliation occurs; users must deactivate/reactivate or press the button (the operator's observed deactivation/reactivation is precisely this gap).
- Fix direction (Phase 2E): safe, idempotent trigger — `upgrader_process_complete` + `is_admin()` tie-breaker calling `reconcile_all()` (protected by `ensure_schema()` and the request-guard; **must not** run on every ordinary request); regression tests incl. "upgrade reconciliation preserves manual overrides / stronger evidence / idempotence".

### AF-04 — `get_matrix()` returns the un-normalized map; `$attribution_response` is dead (ex-F4) · M · Confirmed
- Evidence: `includes/Rest/MatrixController.php:105` builds `$attribution_response = empty($attribution_map) ? new \stdClass() : $attribution_map;` but line **112** returns `'attribution' => $attribution_map` — so a fresh/empty site serializes `'attribution': []` (array), the exact JS-object-shape failure the same method cites and fixes for `$grid` (comment `68-77`, fix at `75-77`).
- Impact: front-end Immer crash after install/first-run (empty attribution), intermittent depending on data presence.
- Fix: return `$attribution_response`; regression test for both populated and empty responses (response-shape contract).

### AF-05 — `RuleRepository::get_all(): array` can return null → fatal TypeError (ex-F5) · L/M · Confirmed
- Evidence: `includes/Rules/RuleRepository.php:56-61` — `return $wpdb->get_results(...)`; null on query failure violates the declared `array` return type; contrast the deliberate `?array` + diagnosable-failure contract one file over (`AttributionResolver::get_all_attributions`, `AttributionResolver.php:686-699`).
- Impact: on DB error/missing table the rules REST surfaces an uncontrolled fatal/500 instead of the schema-recovery path.
- Fix: align semantics (null → diagnosable error, or `array() === is_null` normalization consistent with the SchemaRecovery tests); regression test with failing wpdb double (pattern already exists in suite).

### AF-06 — AuditPage renders misleading "no entries" on fetch failure (ex-F6) · L · Confirmed
- Evidence: store keeps error (`assets/src/store/auditModel.js:12`, `setError` `27-29`, set on failure `:38`); `AuditPage.js:41` destructures **only** `items/page/totalPages/loading/rollingBackId` — `error` unconsumed; failed initial fetch leaves `items = []` → `EmptyState` (`76-77`) implying success.
- Impact: silent failure, no retry affordance.
- Fix: consume `error` and render an error state + retry; test via mocked fetch failure (component test layer exists but requires build review; PHPUnit cannot cover JS — document).

### AF-07 — Baseline e2e mutates the operator's live data; no isolation (ex-F7) · H(hygiene) · Confirmed
- Evidence: `cypress/e2e/attribution/attribution.cy.js:34-89` picks `.first()` row of the live baseline table, flips `is_core`, writes `plugin:cypress-test` / `manual:cypress-test`; `cypress.config.js:26` targets `http://projects.test`; no cleanup (`after()` absent).
- Impact: permanent edits to shared test-site data (this is in-scope contamination for the audit's own dataset statements).
- Fix (Phase 4): hard guard (env override `CYPRESS_TARGET_URL` allow-list or `SKIP_MUTATION` bail) + documented isolated-DB requirement + cleanup that only restores rows the test itself flipped (record-first pattern). **Do not run until isolation verified**; also re-verify the Cypress binary (see §3).

### AF-08 — Healthy-path schema checks skip column probes (ex-F8) · L · Probable (needs one live/witness case)
- Evidence: `Database.php:528-546` fast-path returns true on version-match + tables-present without probing columns; `maybe_upgrade` healthy path likewise only checks `missing_tables()` (`597-614`); the in-code comment (`536-539`) declares the trade-off. `schema_health()` **does** probe columns (`175-200`) but only runs inside `run_recovery`.
- Impact: a column dropped/altered out-of-band on a version-matching DB is never repaired until an unrelated version bump/missing table triggers recovery; per-request `ensure_schema()` keeps reporting healthy, so writes then fail with engine errors.
- Fix (Phase 3.7): add the same cheap missing-columns probe to `maybe_upgrade`'s healthy path (admin/cron-only; once per request via the existing guard — non-destructive, `dbDelta`-verified repair only). Regression test: modeled legacy column layout + version-current + tables-present → repair triggers and version preserved.

### AF-09 — `arm_schema_error` survives uninstall (ex-F9) · L · Confirmed
- Evidence: `uninstall.php:39-41` (and multi-site loop `56-58`) delete `arm_db_version`, `arm_settings`, `arm_baseline_captured` only; `Database.php:70` (`SCHEMA_ERROR_OPTION = 'arm_schema_error'`) is plugin-owned and never removed.
- Impact: orphaned diagnostic option after plugin deletion (contradicts the plugin's own "clean uninstall → diagnosable leftovers" hygiene).
- Fix: add `delete_option('arm_schema_error')` to both branches; test contract via uninstall-simulation where feasible (Phase 3.8: preserve user data by default — only this plugin's own options are removed).

### AF-10 — Release-metadata placeholders + missingBuild artifacts (ex-F10) · L · Confirmed
- Evidence: `package.json:35` `"license": "UNLICENSED"` (vs header GPL v2+ `advanced-role-manager.php:10-11`, composer `GPL-2.0-or-later`); no `version` field; `Author: Your Name` (`advanced-role-manager.php:9`); `Plugin URI: https://example.com/advanced-role-manager` (`:4`); `Contributors: yourname` (`readme.txt:2`); `languages/` is **empty** verified, while `Domain Path: /languages` (`:13`) and `Plugin::load_textdomain` (`Plugin.php:71-76`) expect `.mo/.pot` there; readme `Tested up to: 6.7` under an actual 7.1.3 install.
- Impact: wp.org parity/metadata incoherence; translation pipeline missing; release blockers.
- Fix (Phase 5): add real .pot generation + shipping procedure; fix package.json license/version; **author/URI values require the owner — use explicit TODO and report as release blocker, do not fabricate**; verify LTR/RTL admin layouts remain intact (visual/manual step, operator-side).

### AF-11 — `sanitize_key()` silently rewrites role/capability identifiers in write paths (ex-F11) · M · Confirmed
- Evidence: `MatrixController::bulk_update` (`MatrixController.php:140-141`) and `AttributionController::add_baseline_entry` (`AttributionController.php:165-167`) call `sanitize_key()` on user-provided identifiers; the repository documents the exact foot this violates (`RuleRepository.php:47-54`, `IDENTIFIER_PATTERN = /^[A-Za-z0-9_.\.\-]{1,191}$/`, "never silently transform a meaningful identifier").
- Impact: mixed-case or dotted identifiers become different identifiers (e.g. `EditPosts` → `editposts`) written to audit/baseline/attribution with the wrong identity — a silent data-corruption vector rather than a validation failure.
- Fix (Phase 3.5): consistent policy = **validate** against `IDENTIFIER_PATTERN`, reject with 400 + explicit field names; no transformation. Regression tests for valid mixed-case reject/pass behavior in every affected controller.

### AF-12 — `resolve_plugin_from_file()` returns truthy `'unknown'` that becomes a permanent high-confidence row (ex-F12) · M · Confirmed
- Evidence: `BacktraceTracker.php:233-258` — plain `return 'unknown'` when the caller path matches none of WP_PLUGIN_DIR / theme root / mu-plugins (`:258`); `BacktraceTracker.php:91` passes it as `$caller_plugin` → `apply_backtrace_hint` (`AttributionResolver.php:62-73`) calls `upsert_attribution(..., 'unknown', 'high', 'layer2_backtrace')` → row stored `unknown/high`, excluded from later correction because `apply_layer3_classification` protects any non-layer-3 row (`AttributionResolver.php:639-641`).
- Impact: unresolvable call sites permanently look "high-confidence Layer-2", polluting stats and blocking honest low-confidence states.
- Fix (Phase 2D): return `null` on unresolved paths and skip the attribution write (event still lands in `backtrace_log` for diagnostics), or store at low confidence — decision recorded in Phase 1 doc; regression tests for the unknown-path case.

### AF-13 — Rollback paths lack administrator protection parity (ex-F13) · M · Confirmed
- Evidence: `RollbackService.php:94-96` blocks administrator **only** in the `update_role_caps` case; `restore_capability_state()` (`143-174`) and the `create_role` case (`64-69` → `remove_role()` unguarded) perform admin-role writes without that guard; compare MatrixController's deliberate protection (`MatrixController.php:155-164`, "SAFETY: never allow revoking … administrator").
- Impact: any historical audit row whose `before_state` says a cap was absent on administrator could, on rollback, strip it (defense-in-depth breach; today only the matrix blocks admin revokes — AuditLogger history or wc-legacy entries could still flow through rollback).
- Fix (Phase 3.6): same administrator guard in all rollback write paths (deny with translated error); regression tests replaying admin-affecting audit rows.

### AF-14 — Deleted roles/caps leave orphan attribution/baseline rows forever (ex-F15) · L/M · Confirmed
- Evidence: repo-wide grep — no `DELETE` on `arm_source_attribution`/`arm_core_baseline` anywhere in runtime code (`AttributionResolver`/`CoreBaselineReference` only INSERT/UPDATE; `Cleanup.php:35,45` ages out audit/backtrace only; tables are only dropped in `uninstall.php`). `BacktraceTracker` comment (`AttributionResolver.php:71-73`) explicitly says removals are deliberately not re-attributed but no prune hook exists.
- Impact: stale DB rows; potential reuse collision when the same cap/role is re-registered (hash-unique row revives with resurrected provenance); DB hygiene drift.
- Fix (Phase 1 decision + Phase 3 backend): conservative prune driven by observed removal events (Layer 2 evidence only), never blanket cleanup; or explicit operator-approved maintenance routine. No existing DB rows may be modified merely to tidy up (task rule 5/9).

### AF-15 — Hardcoded canonical role-capability template drifts from this WordPress version (ex-F18) · L · Confirmed (vs WP 7.1.3 runtime source)
- Evidence: this install's authoritative role-creation chain is `wp-admin/includes/schema.php:752-969` (`populate_roles_100…_300`). Diffing `AttributionResolver::WP_CORE_ROLES/WP_CORE_ROLE_CAPABILITIES` (`AttributionResolver.php:535-575`) against it:
  - `assign_categories` listed for **editor** (`:560`) and **author** (`:566`) — the chain never grants it (grep: 0 matches in schema.php); `wp-includes/capabilities.php:751-761` maps it dynamically (`assign_categories → edit_posts`), so roles never receive it statically.
  - `unfiltered_upload` — the chain **does** grant it to administrator (`schema.php:894`, populate_roles_230) but the plugin's administrator template **omits** it.
  - All other chain caps (incl. `export`, `import`, `edit_dashboard`, `update_core`, installs/updates/deletes of plugins/themes, `edit_theme_options`, 2.1 pages/posts block, levels) are present and correct.
- Impact: only via Layer-3 cross-join (requires canonical membership **and** baseline `is_core=1`, `AttributionResolver.php` evidence path `~580-620`): false-negative risk for `unfiltered_upload@administrator` (a real core cap classified unknown/low), false-positive surface for `assign_categories@editor|author` if a plugin ever introduced those into the registry. Data is not corrupted; display-provenance is.
- Fix (Phase 1 §6): align the template with the verified chain (remove `assign_categories` from editor/author sets, add `unfiltered_upload` to administrator), add unit tests locking the template to a WP-version snapshot, and **do not touch historical rows** (idle rows simply fail the cross-join and stay/turn unknown/low on next reconcile — safe).

### AF-16 — Single-source-per-row attribution model (ex-F19) · Design limitation · Confirmed
- Evidence: one row per `item_hash` identity (UNIQUE index contract, tested by `SchemaIndexLimitTest`); `upsert_attribution` ranks replacements (`AttributionResolver.php:147-153`). Simultaneous multi-source / insufficient-evidence / conflicting-source states cannot be represented.
- Fix: none in this release (schema change out of scope); document explicitly in the user-facing docs and the Phase-1 semantics doc.

Additional hygiene items (Low, Confirmed, release checklist): `.phpunit.result.cache` not in `.gitignore` and must be excluded from any release packaging; `cypress-install.log` (build artifacts) excluded from packaging; `dist/app.js` (+`.asset.php`) rebuilt 2026-10-16 01:14 after the latest `assets/src` edits (00:53–01:07) — consistent with a current build, to be re-verified by a fresh `npm run build` in Phase 6 (may produce a diff; not claimed verified now).

## 6. Items that could NOT be reproduced / verified this phase

1. **Live database state** (553 attribution rows; 436 `unknown/low` + 116 `core/medium` Layer-3; the single manually-overridden `unknown/high` row `access_rule_test_page/rule_test_user`; 553 baseline rows with 552 `is_core=1` + operator's manually edited record; 12 baseline-core roles incl. 7 non-standard `content_manager, customer, group_leader, representative, rule_test_user, seller, shop_manager`; no duplicate `item_hash`; `arm_db_version = 1.1.2`; `arm_schema_error` absent; `arm_baseline_captured` present). All are **operator-provided**; consistent with code, but no query was executed this session — verify via the read-only SQL set once authorized.
2. **Which 116 rows are canonical** — plausibly the 5 default roles + canonical template pairs among baseline members (AF-15 diff pending), requires live SQL.
3. **Cypress binary usability** — install log shows a checksum/size mismatch (§3): re-verification required before any e2e run.
4. **Frontend error states beyond code reading** (Immer crash on empty matrix, AuditPage failure state) — verified by code, not by executing the app.
5. **Actual wp.org-facing metadata parity** — pending Phase 5.

## 7. Proposed fix and verification plan (planning only — no code changed)

Sequencing follows the task phases; every file change will be preceded by a timestamped backup (outside the project) and followed by targeted regression tests + full-suite re-run (fresh output, cache-bypassed run like the baseline).

- **P0 (Phase 2 core):** AF-02 label validation/normalization policy; AF-01 complete "Add baseline entry" workflow; AF-12 unresolved-path attribution handling; AF-03 upgrade-reconcile trigger.
- **P1 (Phase 3):** AF-04 response contract fix; AF-05 `get_all` null safety; AF-06 AuditPage error states; AF-11 identifier policy; AF-13 rollback admin guards; AF-08 column-drift probe upgrade; AF-09 `arm_schema_error` uninstall cleanup.
- **P1 data-semantics (Phase 1):** document and implement the backward-compatible `is_core` semantics correction (no blind retagging; AF-15 template diff fix + tests; conservative handling of existing rows; unknown stays unknown when evidence is insufficient).
- **P2 (Phase 4/5):** AF-07 e2e isolation guard (skip e2e unless verified); AF-10 metadata/.pot/dependency usage sweep; test-hygiene (cache file ignore + packaging exclusions).
- **Phases 6/7:** full fresh-suite runs (`--do-not-cache-result`), `npm run build` diff check, lint, REST contract checks, second-pass diff audit, version bump + changelog, final reports (IMPLEMENTATION_REPORT.md, TEST_REPORT.md, RELEASE_CHECKLIST.md).

Tester notes: manual label-override preservation, unfiltered_upload classification, and Idempotence all already have green pre-existing tests (`AttributionEvidenceTest`) to anchor regressions.

**Stop point:** Phase 0 complete. No source file has been modified. Proceeding beyond this point requires (a) operator confirmation of an external backup or authorization of plan-B backups, and (b) acceptance of the fix plan.
