# Final Verification Report — Synergy Role Manager v1.1.15
## Recursion Incident + F-05 + Stateful Compatibility

- **Report date:** 2026-12-27
- **Mission type:** Read-only investigation, verification, evidence consolidation
- **Repository:** `D:\wamp64\www\wordpressProjects\wp-content\plugins\synergy-role-manager`
- **Current HEAD:** `ce75e38b9cc9abd6063c3ed16d0c30193da90ee3` (`Complete 1.1.15 remediation and test coverage`), branch `main`
- **Working tree at mission start/end (before this report):** clean
- **Report file:** `docs/audits/remediation-1.1.15/final-verification-report.md` (the only file created by this mission)
- **Mutation status:** No source, test, fixture, config, translation, build artifact, database, WordPress site setting, or Git state was modified. No build command was run. No test was executed in this mission; all executed counts below are retained prior-remediation evidence, reconciled read-only against the current commit.

---

## 1. Executive Summary

| Subject | Disposition | Summary |
|---|---|---|
| Recursion incident — primary defect | **Technical root cause FIXED AND VERIFIED; overall seven-scenario closure FIXED BUT INSUFFICIENTLY VERIFIED** | The old `is_administrator()` -> `is_super_admin()` -> `WP_User::has_cap()` -> `map_meta_cap` re-entry loop is removed. Real isolated WordPress login/admin page, ordinary-user enforcement, conditional access, and dashboard load passed. Three scenarios (`unfiltered_html`, explicit `delete_users`, Multisite Super Admin) remain **NOT VERIFIED** in a real WordPress runtime. Matrix: **4 PASS / 0 FAIL / 3 NOT VERIFIED**. |
| F-05 | **FIXED BUT INSUFFICIENTLY VERIFIED** | The guide implements coverage of all 11 implemented pages in navigation order in both locales, and PHPUnit/component tests pass. The canonical F-05 definition/acceptance-criteria document was not found in tracked docs; no real-WordPress execution of the guide was performed, and the existing Guide E2E spec is stale (8 sections) and was not run. |
| Stateful Compatibility | **FIXED BUT INSUFFICIENTLY VERIFIED** | Broad component and server-state regression coverage exists and passed (including stale-result, request-order, atomicity, CAS/persistence, RTL/LTR shell tests). No standalone definition/acceptance criteria was found; real-WordPress browser execution of stateful page workflows and unmount/remount persistence is missing (19 of 21 E2E specs not run). |
| Protected regression baselines | **INTACT for protected source/spec surfaces; no source regression observed** | F-22-R2 protected files (`AppLayout.js`, `wpAdminChrome.js`, modal sidebar spec) match prior PASS SHA-256 hashes and are unchanged since `a773104`. F-04 and N-01 surfaces/tests are intact and pass in retained evidence. Rebuilt `dist/app.js`/`dist/app.asset.php` differ from the pre-remediation audit hashes but match the documented deterministic post-remediation build (expected consequence of frontend remediation); this is disclosed, not hidden. |
| Release readiness | **NOT READY** | Deferred licensing blockers `SRM-1115-001` (Critical), `SRM-1115-002` (High), and `SRM-1115-007` (Medium) remain unresolved and out of scope. The plugin must not be marked release-ready. |

**Current-mission executed tests:** 0. This mission was strictly read-only: static source inspection, hash verification, Git checks, and inspection of retained remediation evidence. Runtime tests could not be rerun because the prior disposable WordPress clone/databases were removed and the mission prohibits creating/mutating databases, site configuration, or build outputs.

---

## 2. Environment and Verification Methodology

### 2.1 Current mission environment

- Working directory: `D:\wamp64\www\wordpressProjects\wp-content\plugins\synergy-role-manager`
- Git: clean `main` at `ce75e38` before creating this report; no changes since `a773104` to protected source/spec files.
- Verification method:
  - Read-only source inspection (`src/`, `assets/src/`, `tests/`, `cypress/`).
  - Read-only Git history/diff inspection (`git log`, `git diff`, `git show`, `git grep`, `git status`).
  - Read-only SHA-256 hashing of protected and built files.
  - Read-only parsing of retained evidence JSON/logs under `docs/audits/remediation-1.1.15/evidence/` and prior audit docs under `docs/audits/full-stack-audit-1.1.15/`.
  - No PHPUnit, Cypress, PHP lint, build, HTTP request, database query, or browser run was performed in this mission.

### 2.2 Environment of the retained executed evidence

From `docs/audits/remediation-1.1.15/evidence/environment-remediation.txt` and `test-results.md`:

- PHP 8.2.27 (Xdebug disabled for suite speed)
- Node v26.13.1, npm 12.2.2, Cypress 15.17.0 (Electron 138 headless)
- MySQL via WAMP
- Isolated WordPress clone at `http://127.0.0.1:18099`
- Disposable databases: `srm_remediation_1115`, `srm_mig_1115`, `srm_uninstall_1115`
- Main site `projects.test` and database `wordpress_projects` were not mutated.
- `environment-remediation.txt` was captured while HEAD was `a773104` and remediation changes were uncommitted. The later commit `ce75e38` committed that verified remediation tree. Source mtimes for the final changed files precede the corresponding evidence logs (e.g., `RuleEngine.php` 02:55 vs PHPUnit log 04:28; `ContentAccessService.php` 04:24 vs HTTP results 04:27; `UserGuidePage.js` 00:07 vs Cypress component log 05:11; build log 05:05), and the current clean tree matches that commit. Evidence was not rerun against the commit hash itself; that provenance limitation is recorded in §10.

### 2.3 Evidence distinction used in this report

1. **Real WordPress runtime evidence:** HTTP integration harness and real-browser Cypress runs against the isolated WordPress clone (`127.0.0.1:18099`).
2. **Mocked/component or unit evidence:** PHPUnit suites with WordPress function shims (`tests/phpunit/bootstrap.php`) and Cypress component tests using `cy.mount` with `cy.intercept` API stubs (jsdom/Electron component harness, not WordPress).
3. **Operational user evidence:** User's direct report that the main site Synergy Role Manager admin page now opens without the Xdebug stack-depth fatal. Treated as direct operational confirmation for the main-site admin page, not as independent reproduction of every capability scenario.
4. **Prior isolated runtime status:** The prior clone, temp harness directory, and disposable databases were removed after prior evidence capture. Current mission cannot rerun potentially destructive tests against the main environment and did not recreate them.

---

## 3. Seven-Scenario Recursion Matrix

Legend: **PASS** = verified in real WordPress runtime or direct user operational evidence as indicated; **FAIL** = observed failure; **NOT VERIFIED** = no real-WordPress runtime execution for this scenario (unit/static evidence noted separately and not counted as PASS).

| # | Scenario | Status | Actual environment / execution method | Evidence (retained) | Real WP vs mocked/unit |
|---|---|---|---|---|---|
| 1 | Administrator login and plugin admin page loading — no recursion | **PASS** | Real isolated WordPress clone `127.0.0.1:18099` (HTTP harness login) plus real browser admin-shell run against isolated plugin page (`wp-admin/admin.php?page=synergy-role-manager`); plus user direct report on main site | `evidence/http-results.json`: `auth.login_admin` (GET 200, login POST 302 -> `/wp-admin/`, nonce 200); `evidence/browser/admin-shell.log`: 18/18 passing; `evidence/http-requests.log`; user operational confirmation | Real WordPress runtime (isolated) + direct main-site user confirmation |
| 2 | `unfiltered_html` capability checks — no recursion | **NOT VERIFIED** | No real-WordPress execution of `user_can`/`current_user_can('unfiltered_html')` found in retained evidence. Only rule-validation rejection and static path inspection exist | `evidence/http-results.json`: `rules.protected_capability_rejected:unfiltered_html` only proves a rule cannot target that capability (`400 arm_rule_invalid`). `RuleRepositoryTest` checks protected list includes `unfiltered_html`. Static analysis of `RuleEngine::filter_map_meta_cap()`/`is_administrator()` finds no capability call inside the filter, so no recursion path is visible | Rule meta validation tests (mock/unit) + static inspection; no real-WP capability execution |
| 3 | `delete_users` capability checks — no recursion | **NOT VERIFIED** | Unit test directly exercises the single-site super-admin raw `delete_users` allcaps path with a recursive `is_super_admin()` shim; no explicit real-WordPress `user_can(..., 'delete_users')` execution captured. (Admin login/admin page in scenario 1 is real-WP indirect coverage only) | `RuleEngineTest::testAdministratorExemptionDoesNotRecurseThroughMapMetaCap` (lines 207-228) asserts non-admin user with `allcaps['delete_users'] = true` stays exempt and `$GLOBALS['arm_test_is_super_admin_calls'] === 0`; bootstrap shim at `tests/phpunit/bootstrap.php:493-504` deliberately calls `user_can(..., 'delete_users')` inside `is_super_admin()` | Unit test with shim; not real-WP runtime for explicit `delete_users` check |
| 4 | Actual Multisite Super Admin recognition and capability behavior | **NOT VERIFIED** | Isolated environment was single-site (no multisite network runtime evidence). Multisite branch is reviewed statically only; no dedicated RuleEngine multisite unit test was found (`arm_test_is_multisite` is used by uninstall tests, not RuleEngine tests) | `RuleEngine::is_administrator()` lines 162-166 statically mirrors core `get_super_admins()` + `user_login` membership; `docs/audits/remediation-1.1.15/test-results.md` shows single-site isolated clone facts only. No multisite HTTP/browser/test evidence | Static inspection only; no real Multisite runtime |
| 5 | Ordinary user restrictions remain enforced | **PASS** | Real isolated WordPress HTTP integration harness with real WordPress capability/content APIs and temporary users | `evidence/http-results.json`: `rules.user_can_enforcement_non_admin_denied` (user 3 editor, `edit_posts` = false while rule active); `content.anon_deny_frontend_403`; `content.anon_deny_rest_single_403`; `content.ip_whitelist_unlisted_subscriber_restricted_frontend/rest` 403; `inspector.subscriber_content_check_deny_overall_denied`; `lifecycle.actor_without_promote_users_forbidden` 403; restored state `rules.user_can_restored_after_delete` | Real WordPress runtime (isolated) |
| 6 | Conditional Access behavior remains consistent with pre-incident behavior | **PASS** (with limitation) | Real isolated WordPress HTTP integration exercising frontend/REST/listing/inspector conditional-access rules; unit regression tests for evaluator semantics. Limitation: no pre-incident runtime differential capture exists; consistency is verified against documented/tested intended behavior and the recursion fix only changed `RuleEngine::is_administrator()` | `evidence/http-results.json` content group 92/92 and inspector 3/3: `content.or_true_or_unknown_restricts_anonymous_*`, `content.or_false_or_unknown_inconclusive_allows_*`, `content.unknown_condition_inconclusive_allows`, `content.ip_whitelist_unlisted_*`, `content.ip_blacklist_unlisted_client_not_restricted`, `content.admin_exempt_frontend_and_rest`, `inspector.*`; static diff `a773104..HEAD` for `RuleEngine.php` is limited to `is_administrator()` | Real WordPress runtime (isolated) for current behavior; no historical pre-incident runtime snapshot |
| 7 | Dashboard loading completes without fatal errors | **PASS** | Real isolated WordPress browser admin-shell run loads plugin page at `#/` (Dashboard route) and completes all 18 assertions without fatal; HTTP integration validates backing endpoints; Dashboard component partial-failure tests exist as mocked evidence only | `cypress/e2e/layout/admin-shell.cy.js` line 437 etc. `cy.visitPluginPage('#/')`; `evidence/browser/admin-shell.log`: 18/18 passing, `All specs passed!`; `evidence/cypress-component.log`: `DashboardPartialFailures.cy.js` 4/4 passing (mocked partial failures) | Real WordPress browser runtime (isolated) for page load; component mocked tests for failure edge states |

**Operational confirmation (main site):** The user personally confirmed the plugin admin page opens without the previous Xdebug stack-depth fatal; this is recorded as direct operational evidence for the admin-page symptom, not as a substitute for scenarios 2, 3, and 4 or for full dashboard data-state testing.

**Matrix conclusion:** Primary incident is **PASS** and not reproducible in the real isolated login/admin-page/browser flow with the current code. No FAIL was observed. Three scenarios remain **NOT VERIFIED** in a real WordPress runtime (`unfiltered_html`, explicit `delete_users`, Multisite Super Admin). Therefore overall recursion closure is **FIXED BUT INSUFFICIENTLY VERIFIED** even though the root-cause fix is technically sound by code review and unit test.

---

## 4. Recursion Root-Cause and Prevention Analysis

### 4.1 Exact root cause

Historical code in `src/Rules/RuleEngine.php` registered:

- `RuleEngine::init()` adds `filter_map_meta_cap` to the `map_meta_cap` filter at priority 99 (`L74`).
- Old `is_administrator()` called `is_super_admin( $user_id )` and then `user_has_role( $user_id, 'administrator' )`.

WordPress core single-site path (read-only inspection of `D:\wamp64\www\wordpressProjects\wp-includes\capabilities.php:1177-1198` and `class-wp-user.php:789-836`):

1. `is_super_admin( $user_id )` on single-site executes `$user->has_cap( 'delete_users' )` (core line 1193).
2. `WP_User::has_cap( 'delete_users' )` calls `map_meta_cap( 'delete_users', $this->ID )` (core line 795).
3. `map_meta_cap()` applies the `map_meta_cap` filter, invoking `RuleEngine::filter_map_meta_cap()`.
4. `filter_map_meta_cap()` calls `self::is_administrator( $user_id )` before evaluating rules.
5. Old `is_administrator()` called `is_super_admin( $user_id )` again -> step 1.

Result: unbounded re-entry on single-site capability checks, exhausting the PHP stack; with Xdebug loaded this surfaced as the stack-depth/max-nesting fatal during administrator login/admin page flows.

### 4.2 Current prevention mechanism

Committed in `ce75e38`, `RuleEngine::is_administrator()` (`src/Rules/RuleEngine.php:148-176`):

- Returns false for user ID <= 0 or missing `get_userdata()`.
- Returns true immediately if `$user->roles` contains `'administrator'` (string strict comparison).
- On Multisite (`is_multisite()` true): returns true only if `get_super_admins()` contains `$user->user_login` (mirrors core network super-admin semantics).
- On single-site: returns true only if resolved `$user->allcaps['delete_users']` is non-empty. It reads the already-resolved capability map directly and never calls `is_super_admin()`, `has_cap()`, `user_can()`, or `current_user_can()`.
- `filter_map_meta_cap()` early-returns `$caps` when `$caps === ['do_not_allow']` (preserves super-admin/multisite `do_not_allow` propagation) and when `is_administrator()` is true.
- `user_has_role()` uses only `get_userdata()`; rule evaluation uses repository rows plus `metadata_exists()`/`get_user_meta()` for user-meta conditions, and no capability APIs.

### 4.3 Hook/callback audit

Read-only repository scan of plugin hooks:

- `map_meta_cap` filter: only `RuleEngine::filter_map_meta_cap` (priority 99, 4 args).
- No plugin `user_has_cap` filter and no `has_cap`/`map_meta_cap` callbacks elsewhere in non-licensing `src/`.
- `ContentAccessService` hooks (`template_redirect`, `rest_pre_dispatch`, `ajax_query_attachments_args`, `pre_get_posts`, `posts_clauses`, `comments_clauses`) call `current_user_can('manage_options')`/`user_can()` in enforcement paths; this enters the `map_meta_cap` filter, but `RuleEngine::is_administrator()` no longer calls capability APIs, and `ContentAccessService::decision()` already has an `$evaluating` recursion guard returning `reason: recursive` (`ContentAccessService.php:457-468`). `ContentAccessService::reset()` clears the guard/caches (`L132-140`).
- No nested capability probe exists inside `RuleEngine` condition evaluation (`time`, `ip`, `ownership`, `user_meta`); no other callback in the plugin re-enters the same chain.

### 4.4 Exemption scope and anti-bypass observations

- Administrator exemption applies to role `administrator`, Multisite network super admins by login list, and single-site users whose resolved `allcaps` include `delete_users` — matching core `is_super_admin()` semantics without the recursive probe.
- Non-administrator users are not exempt: `filter_map_meta_cap()` still evaluates rules; `rules.user_can_enforcement_non_admin_denied` shows an editor denied `edit_posts` while a rule is active, and content-access checks show anonymous/subscriber restrictions remain enforced.
- Rule targeting is separately protected: `ProtectedTargets::PROTECTED_CAPABILITIES` includes `manage_options`, `delete_users`, `unfiltered_html`, and other admin/plugin/network caps; `RuleRepository` rejects rules targeting them; `ProtectedTargets::denies_rule_scope()` rejects `administrator` role scope; HTTP checks confirm 30 protected capability rejections and administrator role-scope rejection.
- Regression test: `RuleEngineTest::testAdministratorExemptionDoesNotRecurseThroughMapMetaCap` (lines 207-228) verifies administrator role and raw `delete_users` super-admin exemption, and asserts the recursive `is_super_admin()` shim is called zero times.

### 4.5 Residual recursion risk

- No recursion path is evident in plugin code. Residual maintenance risk: a future condition or filter callback that calls `user_can()`/`current_user_can()`/`is_super_admin()` from inside `filter_map_meta_cap()` or a `map_meta_cap`/`user_has_cap` callback could reintroduce a loop; a non-recursive guard/assertion around filter execution or a test that invokes real WordPress `user_can('delete_users')` and `current_user_can('unfiltered_html')` would harden against that.
- Multisite super-admin branch is statically aligned with core but has no real-Multisite or dedicated unit coverage in retained evidence.

---

## 5. F-05 Investigation and Disposition

### 5.1 Definition/acceptance-criteria search result

A repository-wide search of tracked docs (`docs/` and all tracked text/markdown/json/csv/php/js files, excluding dependencies) found **no standalone original F-05 definition or acceptance-criteria document**. F-05 appears only as:

- A separate outstanding item in `docs/audits/full-stack-audit-1.1.15/audit-report.md:20,352` and `docs/audits/full-stack-audit-1.1.15/verification-notes.md:24`.
- Implementation/test labels:
  - `tests/phpunit/TranslationContractsTest.php:375-430`: docblock “Group F (F-05): the User Guide covers every implemented page, including Role Lifecycle, Access Inspector and Permission Simulator, in both locales and in navigation order.”
  - `cypress/component/UserGuidePage.cy.js:637`: `describe('<UserGuidePage /> - complete page coverage (F-05)', ...)`.

Because the canonical definition is missing, the following acceptance criteria were reconstructed from the labeled tests and implementation intent. This gap is itself a verification/documentation finding.

### 5.2 Reconstructed acceptance criteria

1. User Guide documents every implemented user-facing page, including Role Lifecycle, Access Inspector, and Permission Simulator.
2. Sections appear in plugin navigation order.
3. Both `fa` and `en` locales contain complete section content: non-empty title, purpose, note, at least 3 controls and at least 3 steps? (tests assert >=4 controls and >=3 steps; actual minimums are 4 controls and 3 steps).
4. New pages without screenshots (`lifecycle`, `inspector`, `simulator`) have empty screenshot arrays rather than broken figures; existing 12 screenshots remain provided in both language folders.
5. Localized titles/copy are non-placeholder and the User Guide renders headings, control/step lists, TOC numbering and no figures/placeholders for the new sections.

### 5.3 Implementation verification (static, current HEAD)

- `assets/src/pages/UserGuidePage.js` exports `GUIDE_SECTIONS` with 11 sections in order:
  `getting-started, dashboard, matrix, roles, lifecycle, attribution, audit, inspector, simulator, rules, settings`.
- `assets/src/components/layout/AppLayout.js` navigation order (`navItems`): dashboard `/`, matrix, roles, lifecycle, attribution, audit, inspector, simulator, rules, settings, guide `/guide`; all pages are routed. The guide order matches the non-guide pages plus `getting-started`.
- Locale files `assets/src/i18n/locales/{fa,en}/translation.json` both have all 11 `guide.sections` keys. Read-only inspection:
  - Every section has non-empty `title`, `purpose`, `note`.
  - Controls per section range 4-9 (minimum 4 on Settings); steps 3-7 (minimum 3 on Settings/Dashboard); screenshots: `lifecycle`, `inspector`, `simulator` = 0; other sections total 12 screenshots, matching the 12 PNGs in each of `assets/guide/{fa,en}/`.
- F-05 implementation and labeled tests already existed at `a773104`; remediation commit `ce75e38` only changed duplicate React list keys in `UserGuidePage.js` (SRM-1115-029) and added the corresponding key test, preserving coverage.

### 5.4 Test coverage and results

- `TranslationContractsTest` (16 test methods total, including F-05 method) passed as part of main PHPUnit: **774/774 tests, 4971 assertions**. The F-05 method statically asserts exact 11-section order in both locales, non-empty copy/note, controls/steps minimums, no screenshots for lifecycle/inspector/simulator, localized titles, and source section IDs.
- `UserGuidePage.cy.js` passed **28/28** tests in the Cypress component suite, including the two F-05 tests at lines 637-701 (all 11 headings/order/TOC/controls/steps/note/no figures, English copy localized).
- Real-WordPress guide E2E spec exists at `cypress/e2e/guide/user-guide.cy.js` (8 tests) but **was not executed** in the retained browser evidence (only admin-shell and modal specs were run). It is stale relative to F-05: its `SECTIONS` array contains only 8 IDs (missing `lifecycle`, `inspector`, `simulator`) and it asserts `guide-content section` length 8 while implementation renders 11 sections; it also checks 12 screenshots, which remains consistent. If run unchanged it would fail the section-count/order assertion.

### 5.5 Disposition

**FIXED BUT INSUFFICIENTLY VERIFIED**

- Implementation satisfies all reconstructed F-05 criteria statically; PHPUnit and component tests pass.
- Not verified in real WordPress runtime: guide route was not exercised in a real browser/WordPress evidence run; the existing E2E guide spec is stale and unexecuted; original definition/acceptance criteria are not present in tracked docs.

**Next corrective/verification actions (one subsequent consolidated mission, isolated environment):**

1. Publish/locate the canonical F-05 definition and acceptance criteria in audit docs.
2. Update `cypress/e2e/guide/user-guide.cy.js` to the 11-section set (including lifecycle/inspector/simulator, no screenshots for them, navigation order and localized headings/TOC).
3. Run the updated guide E2E and component tests in a disposable isolated WordPress environment in both `fa` (RTL) and `en` (LTR), capturing logs/screenshots. No source fix is currently indicated.

---

## 6. Stateful Compatibility Investigation and Disposition

### 6.1 Definition/acceptance-criteria search result

A repository-wide search of tracked docs found **no standalone Stateful Compatibility definition or acceptance criteria**. It is referenced only as a separate outstanding item in `docs/audits/full-stack-audit-1.1.15/audit-report.md:20,352` and `docs/audits/full-stack-audit-1.1.15/verification-notes.md:24`. No tracked `KNOWN-ISSUES`, `HANDOFF`, `CHANGELOG`, or audit file defines its scope or pass criteria.

Evaluation therefore uses the mission §6 risk list and existing remediation regression contracts (`F-10`, `F-18`, SRM-1115-012/015/016/017/018/025/026/030 and related stateful behavior). This absence prevents definitive closure against an original definition.

### 6.2 Risk coverage map (retained evidence)

All Cypress component tests use `cy.mount` with API interception/mocks (not real WordPress). HTTP integration checks ran against the isolated real WordPress clone.

| Risk area | Implementation / existing test coverage | Evidence / result | Verification gap |
|---|---|---|---|
| State initialization and hydration | Store models (`assets/src/store/*Model.js`) initialize state and fetch; license state hydration/fail-closed in `LicenseLockedStates.cy.js`; page mounts in component specs; HTTP endpoints initialize/return stored state | `LicenseLockedStates.cy.js` 19/19; component suite 193/193; HTTP integration 193/193; `SettingsPage`/`Dashboard`/`Lifecycle` component specs pass | Component hydration is mocked; real-WP UI hydration only indirectly through admin-shell/modal; no stateful page data-load E2E run |
| State persistence and restoration | HTTP integration settings persistence/restore (7 checks), lifecycle settings/assign/renew/cancel/sweep (28 checks), rules CRUD/ordering (51 checks), attribution/audit; migration matrix persistence (7 scenarios/88 checks); lifecycle dialog reset and settings save guard | `evidence/http-results.json` 193/193; `evidence/mig-*.json` 88/88; `LifecycleHardening.cy.js` 5/5; `SettingsPage.cy.js` 4/4 | No real-browser page reload/restore test for stateful data beyond modal geometry reload; component tests do not persist across browser reload |
| Concurrent / repeated user interactions | `matrixModel.cy.js` in-flight edit preservation during bulk save; `RulesPage.cy.js` atomic filtered reorder/rollback/disabled controls; `ConditionEditor.cy.js` incremental typing; `RuleFormDialog.cy.js` drafts/submission; server CAS/conflict/idempotency in HTTP lifecycle checks | `matrixModel.cy.js` 8/8; `RulesPage.cy.js` 6/6; `ConditionEditor.cy.js` 12/12; `RuleFormDialog.cy.js` 22/22; HTTP lifecycle 28/28 | UI concurrency is mocked component-level; real-WP server CAS/conflict verified via HTTP; no browser-driven real-WP concurrency test |
| Asynchronous request ordering | `StaleResultGuards.cy.js` delayed invalidated responses for Inspector/Simulator; `AuditStateIsolation.cy.js` delayed Dashboard preview vs Audit Log dataset; `LifecyclePage.js` sequence token/cancel guards; `DashboardPartialFailures.cy.js` per-source failure/retry | `StaleResultGuards.cy.js` 7/7; `AuditStateIsolation.cy.js` 4/4; `DashboardPartialFailures.cy.js` 4/4 (all mocked API) | No real-WP browser/network race verification; no E2E run of these flows |
| Component unmount / remount behavior | Limited: `ModalLayoutShift.cy.js` component geometry; browser modal spec repeats modal cycle after full reload (geometry-focused); UserGuide test cleanup restores i18n resources | `ModalLayoutShift.cy.js` 3/3; `modal-sidebar-layout-shift.log` 2/2; `UserGuidePage.cy.js` 28/28 | No dedicated state unmount/remount persistence/isolation test found for stateful pages; component unmount cleanup not systematically tested |
| Stale data and partial failures | `StaleResultGuards` (7), `AuditPageHardening` (3: malformed JSON + locked no-fetch), `DashboardPartialFailures` (4), `LifecycleHardening` (5: error/retry, failed sweep/refetch), `SettingsPage` (4: failed fetch never exposes defaults, recovery) | All pass in component suite 193/193; server-side persistence/failure paths in HTTP checks | All partial-failure UI tests use mocked interception; no real-WP browser failure injection |
| RTL/LTR behavior where state/navigation affected | `MatrixLocale.cy.js` 2/2; `AuditStateIsolation.cy.js` N-01 accessible names 2 tests; `AppLayout.cy.js` 22/22; `UserGuidePage.cy.js` 28/28; `LicenseLockedStates.cy.js` localization tests; real-browser admin-shell 18/18 (fa RTL/en LTR incl. menu/drawer) and modal F-22-R2 2/2 | `evidence/cypress-component.log` 193/193; `evidence/browser/admin-shell.log` 18/18 with disclosed retries; `modal-sidebar-layout-shift.log` 2/2 | Real-WP browser stateful workflows beyond shell/modal not run; RTL/LTR stateful data flows remain component-mocked |
| Consistency between UI state and server-side state | HTTP integration validates server behavior on real isolated WP; component tests validate mocked UI reactions; stores/API endpoints exist for all pages | HTTP 193/193 real WP; component 193/193 mocked | No real-WP end-to-end browser verification of UI state after server mutations/refetch; 19 of 21 E2E specs not executed in retained browser evidence |

### 6.3 Disposition

**FIXED BUT INSUFFICIENTLY VERIFIED**

- Substantial implementation and test coverage exists across the mission risk list, and all retained automated checks passed.
- Closure is not supportable: (a) canonical Stateful Compatibility definition/acceptance criteria are absent from tracked documentation; (b) real-WordPress end-to-end browser execution of stateful page workflows was not performed; (c) unmount/remount/state-persistence coverage is incomplete; (d) existing E2E specs (21 total; only admin-shell and modal executed in retained evidence, 19 unexecuted) were not run against the remediation code.

**Next actions (one subsequent consolidated mission, isolated environment):**

1. Locate or author the canonical Stateful Compatibility definition and acceptance matrix in audit docs.
2. Run the existing stateful E2E specs against a disposable isolated WordPress clone: guide, dashboard, settings, rules (rule-builder/content-access/message/redirect), lifecycle/expiry, inspector, simulator, audit-rollback, attribution, roles, matrix, and responsive tables. Update stale guide spec first.
3. Add/execute an explicit unmount/remount and reload persistence check for stateful pages (matrix pending edits, rules reorder/drafts, audit pagination/filters, settings save/restore, lifecycle dialog state) and RTL/LTR state navigation coverage.
4. Capture logs/screenshots and reconcile with server-side state; no source defect has been confirmed by this investigation.

---

## 7. Protected Regression Baseline Results

### 7.1 Protected F-22-R2 source/spec hashes (current HEAD)

| File | Prior PASS / audit baseline SHA-256 | Current SHA-256 | Status |
|---|---|---|---|
| `assets/src/components/layout/AppLayout.js` | `d7919f09026cd42f164d98b5810adafe6496be0bea68d3bd9e9914da5b0165bc` | `d7919f09026cd42f164d98b5810adafe6496be0bea68d3bd9e9914da5b0165bc` | **MATCH** |
| `assets/src/components/layout/wpAdminChrome.js` | `3b108d688e0c355b7981fdec56d361518797223e1f972ccc2f75f99f1de480ee` | `3b108d688e0c355b7981fdec56d361518797223e1f972ccc2f75f99f1de480ee` | **MATCH** |
| `cypress/e2e/modal-sidebar-layout-shift.cy.js` | `d31a67a013a0904e9b0511304d2e472f98fd978a88985be8b5f7319deda4ca95` | `d31a67a013a0904e9b0511304d2e472f98fd978a88985be8b5f7319deda4ca95` | **MATCH** |

`git diff a773104..HEAD -- assets/src/components/layout/AppLayout.js assets/src/components/layout/wpAdminChrome.js cypress/e2e/modal-sidebar-layout-shift.cy.js` is empty. Protected F-22-R2 decisions remain in place: `anchor={drawerSide}` on permanent Drawer, `syncDrawerInset()` + body/html MutationObserver in `wpAdminChrome.js`, scrollbar compensation and RTL/LTR modal sidebar behavior.

### 7.2 Rebuilt bundle hash disclosure

The full-stack audit (`docs/audits/full-stack-audit-1.1.15/verification-notes.md`) recorded pre-remediation `dist` hashes as protected F-22-R2 baseline matches. Remediation commit `ce75e38` rebuilt `dist/` to include frontend remediation changes (expected; `build-and-package-verification.md` documents deterministic rebuild output). Current hashes:

| File | Pre-remediation audit hash | Current SHA-256 | Status |
|---|---|---|---|
| `dist/app.js` | `7d19d58a785d2ec8e53e883b5e9d48ef109b44cd013faa0e708b93926513da58` | `25c00c83c9daa164fd1bdc9d3fd8fb6cb0a689bb98ca09eb9c508320f5bfade4` | Changed by documented deterministic post-remediation build; matches `evidence/build-production.log` / `build-and-package-verification.md` (`25C00C83...`) |
| `dist/app.asset.php` | `177753ab8947ad0847c7e294362a5597cc6844c32b062bbf640220513b835b1b` | `6a2782552950e11f2f720f74c81e510e7223ce3d6889a8c4b363f5d909639925` | Changed by documented rebuild; matches build evidence (`6A278255...`) |
| `dist/app.css` | Not in prior protected table | `f9dca27fbab0ef2d0b04e44bdcdf79a89b3d684b77746475037fb5d152bebaa1` | Matches build evidence (`F9DCA27F...`, 489 bytes, CDN `@import` removed for finding 027) |

Interpretation: protected **implementation source and protected spec** are unchanged; rebuilt bundle hashes differ from the pre-remediation bundle because other frontend fixes were incorporated. No evidence of F-22-R2 regression: real-browser modal F-22-R2 spec passed **2/2** (Persian RTL + in-memory English LTR, 31s) in isolated WordPress; `admin-shell.log` passed **18/18** (9m52s) with three transient auto-retried assertions disclosed in `evidence/browser/README.md`; component `ModalLayoutShift.cy.js` passed 3/3.

### 7.3 F-04 and N-01

- **F-04:** Concentrated in User Guide sticky app bar/notices geometry and screenshot aspect-ratio tests (`cypress/component/UserGuidePage.cy.js` describe at line 314; `GuideScreenshot.js` aspect ratio reservation). `UserGuidePage.cy.js` passed 28/28 as part of component suite; remediation change to `UserGuidePage.js` was limited to duplicate key stability (SRM-1115-029), not geometry logic. No F-04 source/test regression observed. No standalone F-04 definition document was found beyond test labels/prior audit statements.
- **N-01:** Audit pagination accessible names (`cypress/component/AuditStateIsolation.cy.js:141`, 2 tests within the 4 passing tests; Persian and English accessible names). File unchanged since `a773104`; passed in component suite. No N-01 source/test regression observed.
- Prior audit statements (`audit-report.md:20,352`, `verification-notes.md:22-24`) confirm F-04/N-01 and F-22-R2 were protected and not reopened/altered during the audit.

### 7.4 Baseline verification method and limitation

Existing recent evidence was reused because protected files are unchanged and current mission prohibits rerunning builds/tests or mutating isolated environment. Component suite evidence timestamp (05:11) follows final source changes; build log (05:05) follows source changes; browser logs (modal 04:xx/05:xx, admin-shell 05:01) follow source changes. No baseline test was executed in this mission.

---

## 8. Test Inventory and Exact Counts

### 8.1 Current mission

- **Tests executed in this mission:** **0**
- Static/read-only checks only: Git status/diff/history, source grep/read, SHA-256 hashes, JSON/log parsing.
- No test failed or was skipped by this mission because none was run.

### 8.2 Retained executed suites (prior remediation evidence, not rerun)

| Suite | Scope / environment | Executed | Passed | Failed | Errors / Skipped / Pending | Evidence |
|---|---|---:|---:|---:|---:|---|
| PHPUnit main suite | 64 PHP test files; shimmed WP functions (unit/integration contract) | **774** | **774** | 0 | 0 errors / 0 skipped | `evidence/phpunit-main-final.log`: `OK (774 tests, 4971 assertions)` 1.927s |
| PHP lint | 124 PHP files (production + tests), `php -l` | 124 files | 124 clean | 0 | n/a | `evidence/php-lint-final.log` |
| Real WordPress HTTP integration | Isolated WP clone `127.0.0.1:18099`, DB `srm_remediation_1115`; real WP APIs/auth/content | **193 checks** | **193** | 0 | n/a | `evidence/http-results.json`, `http-run-final1.log`, `http-integration.log`, `http-requests.log` |
| Isolated MySQL migration matrix | Disposable DB `srm_mig_1115`; 7 scenarios | **88 checks** (7 scenarios) | **88** (7/7) | 0 | 0 | `evidence/mig-*.json` (7 files) |
| Real WordPress uninstall verification | Disposable DB `srm_uninstall_1115`; real `uninstall.php` | **25 checks** | **25** | 0 | n/a | `evidence/uninstall-verification.json`, `.log` |
| Cypress component suite | 25 specs; React component harness with `cy.intercept` mocks (not WordPress runtime) | **193 tests** | **193** | 0 | 0 pending / 0 skipped | `evidence/cypress-component.log`: `All specs passed! 02:05 193 193` |
| Cypress real-browser F-22-R2 modal | Isolated WP clone; Persian RTL + English LTR comparison | **2 tests** | **2** | 0 | 0 | `evidence/browser/modal-sidebar-layout-shift.log` (31s) |
| Cypress real-browser admin shell | Isolated WP clone; fa RTL / en LTR viewports/drawer/navigation | **18 tests** | **18** | 0 | 0 (3 assertions passed after Cypress auto-retries; disclosed) | `evidence/browser/admin-shell.log` (9m52s), `evidence/browser/README.md` |
| Production build | `npm run build` (webpack 5.107.2) | 1 build | exit 0 | n/a | 3 performance/size warnings only | `evidence/build-production.log`; deterministic hashes confirmed before/after in `test-results.md` |

**Aggregate executed test/check counts (retained evidence):** PHPUnit 774 tests + Cypress component 193 tests + browser E2E 20 tests = **987 test cases**; plus HTTP integration 193 checks, migration 88 checks, uninstall 25 checks, PHP lint 124 files, build 1. All recorded pass/fail counts above are zero failures except disclosed transient browser retries that passed on retry.

### 8.3 Cypress component spec breakdown (authoritative log counts)

| Spec | Tests | Passed |
|---|---:|---:|
| `App.cy.js` | 5 | 5 |
| `AppLayout.cy.js` | 22 | 22 |
| `AttributionPage.cy.js` | 7 | 7 |
| `AuditPageHardening.cy.js` | 3 | 3 |
| `AuditStateIsolation.cy.js` | 4 | 4 |
| `ConditionEditor.cy.js` | 12 | 12 |
| `DashboardPartialFailures.cy.js` | 4 | 4 |
| `GroupEResponsive.cy.js` | 5 | 5 |
| `LicenseLockedStates.cy.js` | 19 | 19 |
| `LifecycleAndInspector.cy.js` | 6 | 6 |
| `LifecycleHardening.cy.js` | 5 | 5 |
| `MatrixLocale.cy.js` | 2 | 2 |
| `ModalLayoutShift.cy.js` | 3 | 3 |
| `OverlayStacking.cy.js` | 1 | 1 |
| `PageHeader.cy.js` | 4 | 4 |
| `ResponsiveLayouts.cy.js` | 2 | 2 |
| `ResponsiveTable.cy.js` | 5 | 5 |
| `RuleFormDialog.cy.js` | 22 | 22 |
| `RulesPage.cy.js` | 6 | 6 |
| `SettingsPage.cy.js` | 4 | 4 |
| `SourceChip.cy.js` | 6 | 6 |
| `StaleResultGuards.cy.js` | 7 | 7 |
| `StateViews.cy.js` | 3 | 3 |
| `UserGuidePage.cy.js` | 28 | 28 |
| `matrixModel.cy.js` | 8 | 8 |
| **Total (25 specs)** | **193** | **193** |

### 8.4 Repository test inventory and execution coverage

- **PHPUnit:** 64 test files, 774 test methods (matching 774 executed tests); all 774 executed/passed in retained evidence. Includes F-05 translation contract test, recursion regression test, lifecycle/content-access/security contract suites, and untouched deferred licensing contract tests.
- **Cypress component:** 25 spec files, 193 executed/passed. Includes F-05 tests (2 in `UserGuidePage.cy.js:637-701`), F-04 UserGuide geometry tests, N-01 AuditStateIsolation tests (2), F-10 isolation tests (4), F-18 stale-result tests (7), lifecycle/matrix/rules/settings hardening tests.
- **Cypress E2E:** 21 spec files in repository (91 statically declared `it` statements; runtime case count can be higher via viewport/language/modal loops). Retained real-browser evidence executed **2 spec files / 20 runtime tests**: `modal-sidebar-layout-shift.cy.js` (2) and `admin-shell.cy.js` (18 runtime cases). **19 E2E specs were not executed** in retained browser evidence, including `cypress/e2e/guide/user-guide.cy.js` (8 tests, stale 8-section expectation vs 11 actual sections), lifecycle, settings, rules, inspector, simulator, audit-rollback, attribution, dashboard, matrix-grid, roles-crud, content-access/visibility/media/message/redirect/rule-builder/responsive. Current mission executed none of them.
- **Current-mission test execution:** **0** (see §8.1).

---

## 9. Evidence References and Paths

### Prior remediation evidence (retained, read-only inspected)

- `docs/audits/remediation-1.1.15/remediation-report.md`
- `docs/audits/remediation-1.1.15/test-results.md`
- `docs/audits/remediation-1.1.15/regression-verification.md`
- `docs/audits/remediation-1.1.15/build-and-package-verification.md`
- `docs/audits/remediation-1.1.15/security-verification.md`
- `docs/audits/remediation-1.1.15/migration-verification.md`
- `docs/audits/remediation-1.1.15/deferred-items.md`
- `docs/audits/remediation-1.1.15/findings-disposition.md`
- `docs/audits/remediation-1.1.15/changed-files.md`
- `docs/audits/remediation-1.1.15/evidence/environment-remediation.txt`
- `docs/audits/remediation-1.1.15/evidence/phpunit-main-final.log`
- `docs/audits/remediation-1.1.15/evidence/cypress-component.log`
- `docs/audits/remediation-1.1.15/evidence/php-lint-final.log`
- `docs/audits/remediation-1.1.15/evidence/http-results.json`
- `docs/audits/remediation-1.1.15/evidence/http-integration.log`
- `docs/audits/remediation-1.1.15/evidence/http-requests.log`
- `docs/audits/remediation-1.1.15/evidence/http-run-final1.log`
- `docs/audits/remediation-1.1.15/evidence/harness/http-integration.php`
- `docs/audits/remediation-1.1.15/evidence/mig-*.json` (7 files)
- `docs/audits/remediation-1.1.15/evidence/uninstall-verification.json`
- `docs/audits/remediation-1.1.15/evidence/uninstall-verification.log`
- `docs/audits/remediation-1.1.15/evidence/build-production.log`
- `docs/audits/remediation-1.1.15/evidence/licensing-package-recheck.txt`
- `docs/audits/remediation-1.1.15/evidence/package-recheck.txt`
- `docs/audits/remediation-1.1.15/evidence/git-status-final.txt`
- `docs/audits/remediation-1.1.15/evidence/browser/README.md`
- `docs/audits/remediation-1.1.15/evidence/browser/admin-shell.log`
- `docs/audits/remediation-1.1.15/evidence/browser/modal-sidebar-layout-shift.log`
- `docs/audits/remediation-1.1.15/evidence/browser/transient-retry-screenshots/` (4 PNGs)

### Prior audit/reference docs

- `docs/audits/full-stack-audit-1.1.15/audit-report.md` (F-05, Stateful Compatibility, protected baselines references)
- `docs/audits/full-stack-audit-1.1.15/verification-notes.md` (protected baseline hashes; F-05/Stateful note)
- `docs/audits/full-stack-audit-1.1.15/findings-register.md` (deferred licensing findings 001/002/007; package evidence)
- `docs/audits/full-stack-audit-1.1.15/baseline-comparison.txt`
- `docs/audits/full-stack-audit-1.1.15/findings-summary.csv`

### Source/test evidence paths inspected

- `src/Rules/RuleEngine.php` (`init` L74; `filter_map_meta_cap` L84-140; `is_administrator` L148-176; `user_has_role` L181-189; conditions/meta L450-490)
- `src/Core/ProtectedTargets.php`
- `src/Access/ContentAccessService.php` (recursion guard L457-468; `current_user_exempt` L491-496; `subject_is_exempt` L1188-1200)
- `src/Access/ContentAccessEvaluator.php` (`subject_is_exempt` L634-646)
- `tests/phpunit/RuleEngineTest.php:203-228`
- `tests/phpunit/bootstrap.php:336-347,493-522`
- `tests/phpunit/TranslationContractsTest.php:375-430`
- `cypress/component/UserGuidePage.cy.js:637-701` (F-05), `:314` (F-04)
- `cypress/component/AuditStateIsolation.cy.js` (F-10, N-01)
- `cypress/component/StaleResultGuards.cy.js`, `matrixModel.cy.js`, `LifecycleHardening.cy.js`, `SettingsPage.cy.js`, `AuditPageHardening.cy.js`, `RulesPage.cy.js`, `RuleFormDialog.cy.js`, `DashboardPartialFailures.cy.js`, `LicenseLockedStates.cy.js`
- `cypress/e2e/guide/user-guide.cy.js` (stale 8-section E2E spec, unexecuted)
- `cypress/e2e/layout/admin-shell.cy.js`, `cypress/e2e/modal-sidebar-layout-shift.cy.js`
- `assets/src/pages/UserGuidePage.js`, `assets/src/components/guide/GuideScreenshot.js`, `assets/src/components/layout/AppLayout.js`
- `assets/src/i18n/locales/{fa,en}/translation.json`
- `assets/guide/{en,fa}/*.png` (12 each), `assets/guide/README.md`
- `assets/src/components/layout/wpAdminChrome.js`
- `dist/app.js`, `dist/app.asset.php`, `dist/app.css`
- `D:\wamp64\www\wordpressProjects\wp-includes\capabilities.php:1177-1198` (read-only core root-cause check)
- `D:\wamp64\www\wordpressProjects\wp-includes\class-wp-user.php:789-836` (read-only core `has_cap` check)

---

## 10. Outstanding Risks and Limitations

1. **No tests executed in this mission.** All executed counts come from retained prior remediation evidence. Evidence logs predate commit `ce75e38` (captured while remediation changes were uncommitted); file mtimes place final source edits before the logs, the commit matches the verified working tree, and the repository is clean, but the suites were not rerun on the exact commit object.
2. **Isolated runtime environment removed.** No current disposable WordPress clone/database exists; mission constraints forbid creating/mutating site/DB and prohibit running potentially destructive tests on the main environment. Remaining real-WP scenarios require a new disposable environment.
3. **Recursion matrix gaps:** `unfiltered_html` capability check, explicit `delete_users` capability check, and actual Multisite Super Admin behavior were not executed in real WordPress. Multisite code branch has no dedicated unit test either. The primary admin/dashboard/ordinary-user/conditional-access flows passed in isolated real WP (browser/HTTP), and the user confirmed the main admin page opens.
4. **Missing canonical definitions:** No standalone F-05 or Stateful Compatibility definition/acceptance criteria was found in tracked docs; criteria were reconstructed from labeled tests/mission §6 risk list. Stateful Compatibility scope closure needs the original definition or owner-approved criteria.
5. **F-05 real-WP E2E stale/unrun:** `cypress/e2e/guide/user-guide.cy.js` still expects 8 sections (implementation has 11) and was not executed. Component/PHPUnit evidence is strong but mocked/static; no real-WP guide route execution was captured.
6. **Stateful real-WP UI gaps:** 19 of 21 E2E specs were not executed in retained browser evidence; stateful component tests use mocked API interception; no dedicated unmount/remount state persistence test was found. Server-side state behavior is backed by real-WP HTTP integration.
7. **Protected bundle hash deviation:** `dist/app.js` and `dist/app.asset.php` hashes differ from pre-remediation protected audit hashes because remediation rebuilt `dist/`; protected source/spec hashes match and deterministic build evidence matches current files. This is expected but must not be reported as “all five hashes unchanged.”
8. **Transient browser retries disclosed:** admin-shell 18/18 included three assertions that passed only on Cypress retry; modal F-22-R2 first attempt failed due isolated-harness copy/scrollbar issues before final 2/2. Evidence is retained transparently under `evidence/browser/README.md` and retry screenshots; these were harness/transient issues, not code failures, but are limitations of the evidence.
9. **Deferred licensing blockers remain:** `SRM-1115-001` Critical (disabled license gate/missing artifact in package), `SRM-1115-002` High (tests codify bypass), `SRM-1115-007` Medium (settings write ungated) remain unresolved and explicitly out of scope; no licensing files were inspected or modified in this mission. **Release readiness remains NOT READY.**
10. **No source/test/build/config/DB/Git mutation:** Confirmed read-only; only this report file was created (untracked). The main WordPress site/database was not touched. No build commands were run.

---

## 11. Final Recommendation

### Technical remediation status

- **Recursion incident root cause:** Technically remediated. `RuleEngine::is_administrator()` no longer invokes `is_super_admin()` (or any capability API) inside the `map_meta_cap` filter; it inspects roles, Multisite super-admin list, and single-site resolved `allcaps['delete_users']` directly. No residual plugin callback chain or scope bypass was found by static review; unit recursion regression test passes; primary real-WP login/admin page/browser flow passes. **No further source fix is indicated by this investigation.**
- **F-05:** Implementation meets reconstructed acceptance criteria in source and locale data; no source fix indicated. Required work is updating the stale real-WP guide E2E spec and documenting the canonical definition.
- **Stateful Compatibility:** Existing guards and broad component/server-state tests pass; no confirmed source defect. Required work is definition documentation and real-WP browser E2E coverage (including unmount/remount/persistence scenarios).
- **Prior in-scope remediation:** Retained prior evidence supports 27 in-scope findings fixed and verified within the declared isolated harness; they are not re-adjudicated here.

### Verification completeness status

- **Incomplete / requires one consolidated verification follow-up.** Recursion matrix is **4 PASS / 0 FAIL / 3 NOT VERIFIED**; F-05 and Stateful Compatibility are **FIXED BUT INSUFFICIENTLY VERIFIED**. The remaining work is verification, not confirmed code remediation:
  1. In a disposable isolated WordPress environment, execute and capture:
     - real `user_can`/`current_user_can` checks for `unfiltered_html` and `delete_users`;
     - a Multisite Super Admin recognition/capability test (or isolated multisite environment) for `RuleEngine::is_administrator()`;
     - updated Guide E2E (11 sections) in `fa` RTL and `en` LTR;
     - stateful E2E specs (lifecycle, settings, rules, inspector, simulator, audit, dashboard, matrix, roles, attribution, etc.) plus unmount/remount/persistence checks.
  2. Publish/locate canonical F-05 and Stateful Compatibility definitions/acceptance criteria and reconcile results against them.
  3. Update stale E2E expectations (`cypress/e2e/guide/user-guide.cy.js`) in the next authorized remediation/verification mission (test-only change; not done here).
- Optionally add a real-WordPress regression test that runs capability checks through actual core `WP_User::has_cap`/`user_can()` (not only the shim) and a guard/check to prevent future capability calls inside `filter_map_meta_cap()`; this is hardening, not a confirmed current defect.

### Release readiness

**NOT READY — RELEASE BLOCKED.**

- Do not mark Synergy Role Manager v1.1.15 release-ready based on these three investigations.
- Deferred licensing findings remain unresolved release blockers: **SRM-1115-001 (Critical)**, **SRM-1115-002 (High)**, **SRM-1115-007 (Medium)**. They require a separate licensing-scoped decision/remediation mission and are untouched here.
- Even after licensing closure, the three NOT VERIFIED recursion scenarios, F-05 real-WP E2E gap, and Stateful Compatibility real-WP E2E/definition gaps should be closed before an unconditional release recommendation.
